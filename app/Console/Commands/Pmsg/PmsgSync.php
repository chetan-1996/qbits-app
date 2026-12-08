<?php

namespace App\Console\Commands\Pmsg;

use App\Models\Pmsg\OemDevice;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Nightly rollup for the PMSGMBY OEM APIs.
 *
 * 1. Syncs clients → oem_devices (gateway/inverter serials, metadata).
 * 2. Rolls up day-wise kWh → oem_daily_generation so API 3 answers from
 *    local data only (the portal must get a response within 30 s — we cannot
 *    call Aotai/ShineMonitor live).
 *
 * Existing tables are only READ — nothing in them is modified.
 * Spec: each day's final value must be available by 23:55 IST.
 */
class PmsgSync extends Command
{
    protected $signature = 'pmsgmby:sync
                            {--days=1 : Sync N days ending today (IST)}
                            {--from= : Start date YYYY-MM-DD (overrides --days)}
                            {--to= : End date YYYY-MM-DD}
                            {--devices-only : Only refresh oem_devices, skip generation}
                            {--gen-only : Skip device registry sync, only generation}
                            {--flags= : server_flags to include, comma separated (default "0,2")}';

    protected $description = 'Sync OEM device registry + daily generation for the National Portal APIs';

    public function handle(): int
    {
        DB::disableQueryLog();

        $from = $this->option('from')
            ? Carbon::parse($this->option('from'), 'Asia/Kolkata')
            : Carbon::today('Asia/Kolkata')->subDays(max(0, (int) $this->option('days') - 1));
        $to = $this->option('to')
            ? Carbon::parse($this->option('to'), 'Asia/Kolkata')
            : Carbon::today('Asia/Kolkata');

        if (!$this->option('gen-only')) {
            $this->info("Syncing devices…");
            $deviceCount = $this->syncDevices();
            $this->info("  {$deviceCount} devices synced.");
        }

        if (!$this->option('devices-only')) {
            $this->info("Syncing generation {$from->toDateString()} → {$to->toDateString()}…");
            $rows = $this->syncGeneration($from, $to);
            $this->info("  {$rows} day-rows upserted.");
        }

        // 90-day request log retention — Spec Section 9.4
        DB::table('oem_api_request_logs')
            ->where('created_at', '<', now()->subDays(config('pmsgmby.log_retention_days', 90)))
            ->delete();

        return Command::SUCCESS;
    }

    /* ================= DEVICES ================= */

    private function syncDevices(): int
    {
        $count   = 0;
        $synced  = [];
        $flags   = $this->deviceFlags();

        DB::table('clients')
            ->whereIn('server_flag', $flags)
            ->orderBy('id')
            ->lazyById(200)
            ->each(function ($client) use (&$count, &$synced) {
            // Inverter nameplate serial: iSerial if present. The platform does
            // not capture nameplate serials today (iSerial is sent empty at
            // registration and inverter_type holds the MODEL name), so we fall
            // back to the device identity serial — dongle/collector — to keep
            // one unique row per installation until real serials are populated.
            // Device identity serial: flag=1 → collector (device IMEI);
            // flag=0/2 → dongle/collector serial. iSerial takes priority
            // when a real nameplate serial is ever populated.
            $gateway = ((int) $client->server_flag === 1)
                ? $client->collector
                : ($client->dongle_no ?: $client->collector);
            $serial  = $client->iserial ?: $gateway;
            $norm    = OemDevice::normalizeSerial($serial);

            if ($norm === '' || strlen($norm) > 50) {
                return; // cannot be served by the OEM API without a serial
            }

            $dongle = $client->dongle_no
                ? DB::table('dongles')->where('dongle_id', $client->dongle_no)->first()
                : null;

            // Own MQTT dongles use an M2M SIM; TP-Link/ShineMonitor uses Wi-Fi;
            // Aotai loggers are classified as OTHER.
            $connectivity = match ((int) $client->server_flag) {
                1 => 'M2M_SIM',
                2 => 'WIFI',
                default => 'OTHER',
            };

            $imei = $dongle->imei ?? (((int) $client->server_flag) === 1 ? $client->collector : null);

            $plant = DB::table('plant_infos')
                ->where('user_id', $client->id)
                ->orderByDesc('id')
                ->first()
                ?? DB::table('plant_infos')->where('atun', $client->username)->where('server_flag', $client->server_flag)->orderByDesc('id')->first();

            [$firstComm, $lastComm] = $this->commWindow($client);

            OemDevice::updateOrCreate(
                ['normalized_serial' => $norm],
                [
                    'serial'                    => substr((string) $serial, 0, 50),
                    'client_id'                 => $client->id,
                    'gateway_serial'            => $gateway ? substr((string) $gateway, 0, 50) : null,
                    'normalized_gateway_serial' => OemDevice::normalizeSerial($gateway) ?: null,
                    'imei'                      => $imei ? substr((string) $imei, 0, 15) : null,
                    'connectivity_type'         => $connectivity,
                    'model'                     => $client->inverter_type ? substr((string) $client->inverter_type, 0, 50) : null,
                    'firmware_version'          => $this->fwVersion($imei ?: $client->collector),
                    'rated_capacity_kw'         => $plant->capacity ?? null,
                    'plant_name'                => $client->plant_name ?: ($plant->plant_name ?? null),
                    'address'                   => $this->composeAddress($client, $plant),
                    'latitude'                  => $client->latitude ?: null,
                    'longitude'                 => $client->longitude ?: null,
                    'first_communication_at'    => $firstComm ?? $client->created_at,
                    'last_communication_at'     => $lastComm,
                    'server_flag'               => (int) $client->server_flag,
                ]
            );

            $count++;
            $synced[] = $norm;
        });

        // Devices outside the synced scope are removed (with their generation
        // rows) so oem_devices always matches the selected flags.
        $stale = OemDevice::whereNotIn('normalized_serial', $synced)
            ->pluck('normalized_serial');
        if ($stale->isNotEmpty()) {
            DB::table('oem_daily_generation')->whereIn('normalized_serial', $stale)->delete();
            OemDevice::whereIn('normalized_serial', $stale)->delete();
        }

        return $count;
    }

    /**
     * server_flags served by the OEM APIs. flag=1 (own MQTT dongles) is
     * excluded by default; override for testing with --flags=1 or 0,1,2.
     */
    private function deviceFlags(): array
    {
        $raw = (string) $this->option('flags');
        if ($raw === '') {
            return [0, 2];
        }

        return array_values(array_filter(array_map('intval', explode(',', $raw))));
    }

    /**
     * Latest FW_VER from the heartbeat payload (telemetry_heartbeat).
     * inverter_id column holds the payload IMEI.
     */
    private function fwVersion(?string $imei): ?string
    {
        if (!$imei) {
            return null;
        }

        $payload = DB::table('telemetry_heartbeat')
            ->where('inverter_id', $imei)
            ->orderByDesc('id')
            ->value('payload');

        $decoded = $payload ? json_decode($payload, true) : null;

        return $decoded['FW_VER'] ?? null;
    }

    private function commWindow(object $client): array
    {
        // flag=1 devices: live MQTT heartbeat gives true first/last contact
        if ((int) $client->server_flag === 1 && $client->collector) {
            return [
                DB::table('telemetry_heartbeat')->where('inverter_id', $client->collector)->min('created_at'),
                DB::table('telemetry_heartbeat')->where('inverter_id', $client->collector)->max('created_at'),
            ];
        }

        $plantNo = DB::table('plant_infos')->where('user_id', $client->id)->orderByDesc('id')->value('plant_no');
        if ($plantNo) {
            return [
                DB::table('solar_power_logs')->where('plant_id', $plantNo)->min('record_date'),
                DB::table('solar_power_logs')->where('plant_id', $plantNo)->max('record_date'),
            ];
        }

        return [null, null];
    }

    private function composeAddress(object $client, ?object $plant): ?string
    {
        $parts = array_filter([
            $plant->city ?? $client->city_name ?? null,
            $plant->district ?? null,
            $plant->province ?? null,
            $plant->country ?? null,
        ]);

        return $parts ? substr(implode(', ', array_unique($parts)), 0, 500) : null;
    }

    /* ================= GENERATION ================= */

    private function syncGeneration(Carbon $from, Carbon $to): int
    {
        $rows = 0;
        $fromStr = $from->toDateString();
        $toStr   = $to->toDateString();
        $flags   = $this->deviceFlags();

        // server_flag=1: own MQTT telemetry → telemetry_daily_tkwh (collector_id = IMEI)
        if (in_array(1, $flags, true)) {
            $collectorMap = OemDevice::where('server_flag', 1)
                ->pluck('normalized_serial')
                ->mapWithKeys(fn ($s) => [$s => $s]); // flag=1 serial IS the collector IMEI
            $userMap = OemDevice::where('server_flag', 1)->pluck('normalized_serial', 'client_id');
            $etotMap = DB::table('plant_infos')->whereIn('user_id', $userMap->keys())
                ->pluck('etot', 'user_id');

            if ($collectorMap->isNotEmpty()) {
                DB::table('telemetry_daily_tkwh')
                    ->where(function ($q) use ($userMap, $collectorMap) {
                        $q->whereIn('user_id', $userMap->keys())
                            ->orWhereIn('collector_id', $collectorMap->keys());
                    })
                    ->whereBetween('record_date', [$fromStr, $toStr])
                    ->orderBy('id')
                    ->lazyById(1000)
                    ->each(function ($r) use (&$rows, $collectorMap, $userMap, $etotMap) {
                        $serial = $collectorMap[OemDevice::normalizeSerial($r->collector_id)]
                            ?? $userMap[$r->user_id]
                            ?? null;
                        if (!$serial) {
                            return;
                        }
                        $this->upsertDay(
                            $serial,
                            $r->record_date,
                            $r->tkwh !== null ? (float) $r->tkwh : null,
                            isset($etotMap[$r->user_id]) ? (float) $etotMap[$r->user_id] : null
                        );
                        $rows++;
                    });
            }
        }

        // server_flag=0: Aotai → solar_power_logs (plant_id = plant_no)
        $plantSerials = OemDevice::where('server_flag', 0)
            ->pluck('normalized_serial', 'client_id');
        if ($plantSerials->isNotEmpty()) {
            $plantMap = DB::table('plant_infos')
                ->whereIn('user_id', $plantSerials->keys())
                ->select('plant_no', 'user_id', 'etot')
                ->get()
                ->mapWithKeys(fn ($p) => [
                    $p->plant_no => [
                        'serial' => $plantSerials[$p->user_id] ?? null,
                        'etot'   => $p->etot !== null ? (float) $p->etot : null,
                    ],
                ])
                ->filter(fn ($v) => $v['serial'] !== null);

            if ($plantMap->isNotEmpty()) {
                DB::table('solar_power_logs')
                    ->whereIn('plant_id', $plantMap->keys())
                    ->whereBetween('record_date', [$fromStr, $toStr])
                    ->orderBy('id')
                    ->lazyById(1000)
                    ->each(function ($r) use (&$rows, $plantMap) {
                        $this->upsertDay(
                            $plantMap[$r->plant_id]['serial'],
                            $r->record_date,
                            $r->eday !== null ? (float) $r->eday : null,
                            $plantMap[$r->plant_id]['etot']
                        );
                        $rows++;
                    });
            }
        }

        return $rows;
    }

    private function upsertDay(string $serial, string $date, ?float $kwh, ?float $etot = null): void
    {
        DB::table('oem_daily_generation')->updateOrInsert(
            ['normalized_serial' => $serial, 'date' => $date],
            [
                'energy_kwh'   => $kwh !== null ? round($kwh, 3) : null,
                'lifetime_kwh' => $etot !== null ? round($etot, 3) : null,
                'data_status'  => $kwh !== null ? 'ACTUAL' : 'NO_DATA',
                'updated_at'   => now(),
                'created_at'   => now(),
            ]
        );
    }
}
