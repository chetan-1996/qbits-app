<?php

namespace App\Http\Controllers\Pmsg;

use App\Models\Pmsg\OemDailyGeneration;
use App\Models\Pmsg\OemDevice;
use App\Support\Pmsg\PmsgCode;
use App\Support\Pmsg\Responder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * API 3 — Daily Generation (Spec Section 7).
 * POST /pmsgmby/v1/generation/daily
 */
class DailyGenerationController extends PmsgBaseController
{
    public function daily(Request $request): JsonResponse
    {
        if ($this->isMalformedBody($request)) {
            return Responder::failure($request, PmsgCode::MALFORMED_JSON);
        }

        $body = $this->decodedBody($request);

        // Mandatory fields — PMSG-1202
        $missing = [];
        foreach (['inverterSerialNumbers', 'fromDate', 'toDate'] as $field) {
            if (!array_key_exists($field, $body) || $body[$field] === null || $body[$field] === '') {
                $missing[] = ['field' => $field, 'code' => PmsgCode::FIELD_MISSING, 'message' => "{$field} is required"];
            }
        }
        if ($missing) {
            return Responder::failure($request, PmsgCode::FIELD_MISSING, null, $missing);
        }

        // Type checks — PMSG-1208
        if (!is_array($body['inverterSerialNumbers'])) {
            return Responder::failure($request, PmsgCode::INVALID_FIELD_VALUE, null, [
                ['field' => 'inverterSerialNumbers', 'code' => PmsgCode::INVALID_FIELD_VALUE, 'message' => 'inverterSerialNumbers must be an array'],
            ]);
        }

        $serials = array_values(array_unique($body['inverterSerialNumbers']));

        if (count($serials) === 0) {
            return Responder::failure($request, PmsgCode::FIELD_MISSING, null, [
                ['field' => 'inverterSerialNumbers', 'code' => PmsgCode::FIELD_MISSING, 'message' => 'inverterSerialNumbers must not be empty'],
            ]);
        }

        // Max 1,000 serials — PMSG-1206
        if (count($serials) > config('pmsgmby.max_daily_serials', 1000)) {
            return Responder::failure($request, PmsgCode::TOO_MANY_ITEMS);
        }

        // Date format YYYY-MM-DD and real dates — PMSG-1203
        $from = $this->parseDate($body['fromDate']);
        $to   = $this->parseDate($body['toDate']);

        $dateErrors = [];
        if ($from === null) {
            $dateErrors[] = ['field' => 'fromDate', 'code' => PmsgCode::INVALID_DATE_FORMAT, 'message' => 'fromDate must be in YYYY-MM-DD format'];
        }
        if ($to === null) {
            $dateErrors[] = ['field' => 'toDate', 'code' => PmsgCode::INVALID_DATE_FORMAT, 'message' => 'toDate must be in YYYY-MM-DD format'];
        }
        if ($dateErrors) {
            return Responder::failure($request, PmsgCode::INVALID_DATE_FORMAT, null, $dateErrors);
        }

        // Range checks — PMSG-1204 (toDate before fromDate, or in the future; IST today)
        if ($to->lt($from) || $to->gt(Carbon::today('Asia/Kolkata'))) {
            return Responder::failure($request, PmsgCode::INVALID_DATE_RANGE, null, [
                ['field' => 'toDate', 'code' => PmsgCode::INVALID_DATE_RANGE, 'message' => 'toDate must not be before fromDate or in the future'],
            ]);
        }

        // Resolve submitted serials (as submitted, in order) → normalized → device
        $normalized = array_map(fn ($s) => OemDevice::normalizeSerial(is_string($s) ? $s : ''), $serials);

        $devices = OemDevice::whereIn('normalized_serial', array_filter($normalized))
            ->get()
            ->keyBy('normalized_serial');

        // One query for the whole range — Section 9.3 (no pagination)
        $rows = OemDailyGeneration::whereIn('normalized_serial', array_filter($normalized))
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->get(['normalized_serial', 'date', 'energy_kwh', 'data_status'])
            ->groupBy('normalized_serial')
            ->map(fn ($list) => $list->keyBy(fn ($r) => $r->date->toDateString()));

        // Lifetime energy: latest stored lifetime_kwh up to toDate, per serial
        $latestDates = OemDailyGeneration::whereIn('normalized_serial', array_filter($normalized))
            ->where('date', '<=', $to->toDateString())
            ->whereNotNull('lifetime_kwh')
            ->selectRaw('normalized_serial, MAX(date) AS d')
            ->groupBy('normalized_serial');

        $lifetime = OemDailyGeneration::query()
            ->joinSub($latestDates, 'l', function ($j) {
                $j->on('oem_daily_generation.normalized_serial', '=', 'l.normalized_serial')
                    ->on('oem_daily_generation.date', '=', 'l.d');
            })
            ->pluck('oem_daily_generation.lifetime_kwh', 'oem_daily_generation.normalized_serial');

        $dates = [];
        for ($d = $from->copy(); $d->lte($to); $d->addDay()) {
            $dates[] = $d->toDateString();
        }

        $inverters = [];
        foreach ($serials as $i => $submitted) {
            $norm   = $normalized[$i];
            $device = $norm !== '' ? $devices->get($norm) : null;

            // Unknown serial — not an error: null fields, rest processed normally (Section 7.3)
            if (!$device) {
                $inverters[] = [
                    'serialNumber'       => is_scalar($submitted) ? (string) $submitted : '',
                    'maxDailyEnergyKwh'  => null,
                    'totalEnergyKwh'     => null,
                    'lifetimeEnergyKwh'  => null,
                    'dailyGeneration'    => null,
                ];
                continue;
            }

            $daily = [];
            $max   = null;
            $total = null;

            foreach ($dates as $date) {
                $row = $rows->get($norm)?->get($date);
                $energy = $row?->energy_kwh;

                $daily[] = [
                    'date'       => $date,
                    'energyKwh'  => $energy !== null ? (float) $energy : null,
                    'dataStatus' => $energy !== null ? ($row->data_status ?: 'ACTUAL') : 'NO_DATA',
                ];

                if ($energy !== null) {
                    $total = ($total ?? 0) + (float) $energy;
                    $max   = $max === null ? (float) $energy : max($max, (float) $energy);
                }
            }

            $inverters[] = [
                'serialNumber'       => (string) $submitted,
                'maxDailyEnergyKwh'  => $max !== null ? round($max, 3) : null,
                'totalEnergyKwh'     => $total !== null ? round($total, 3) : null,
                'lifetimeEnergyKwh'  => isset($lifetime[$norm]) ? round((float) $lifetime[$norm], 3) : null,
                'dailyGeneration'    => $daily,
            ];
        }

        return Responder::success($request, [
            'fromDate'  => $from->toDateString(),
            'toDate'    => $to->toDateString(),
            'unit'      => 'kWh',
            'inverters' => $inverters,
        ], 'Generation data retrieved successfully');
    }

    /**
     * Strict YYYY-MM-DD + real date check (PMSG-1203).
     */
    private function parseDate(mixed $value): ?Carbon
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        [$y, $m, $d] = explode('-', $value);
        if (!checkdate((int) $m, (int) $d, (int) $y)) {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d', $value, 'Asia/Kolkata')->startOfDay();
    }
}
