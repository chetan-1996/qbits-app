<?php

namespace App\Http\Controllers\Pmsg;

use App\Models\Pmsg\OemDevice;
use App\Support\Pmsg\PmsgCode;
use App\Support\Pmsg\Responder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * API 2 — Verify Devices (Spec Section 6).
 * POST /pmsgmby/v1/devices/verify
 */
class DeviceVerifyController extends PmsgBaseController
{
    public function verify(Request $request): JsonResponse
    {
        if ($this->isMalformedBody($request)) {
            return Responder::failure($request, PmsgCode::MALFORMED_JSON);
        }

        $body = $this->decodedBody($request);

        // Type checks — PMSG-1208
        $typeErrors = [];
        foreach (['gatewaySerialNumbers', 'inverterSerialNumbers'] as $field) {
            if (array_key_exists($field, $body) && !is_array($body[$field])) {
                $typeErrors[] = ['field' => $field, 'code' => PmsgCode::INVALID_FIELD_VALUE, 'message' => "{$field} must be an array"];
            }
        }
        if (array_key_exists('includeMetadata', $body) && !is_bool($body['includeMetadata'])) {
            $typeErrors[] = ['field' => 'includeMetadata', 'code' => PmsgCode::INVALID_FIELD_VALUE, 'message' => 'includeMetadata must be a boolean'];
        }
        if ($typeErrors) {
            return Responder::failure($request, PmsgCode::INVALID_FIELD_VALUE, null, $typeErrors);
        }

        $gateways  = array_values(array_unique($body['gatewaySerialNumbers'] ?? []));
        $inverters = array_values(array_unique($body['inverterSerialNumbers'] ?? []));

        // At least one non-empty list required — PMSG-1202
        if (count($gateways) === 0 && count($inverters) === 0) {
            return Responder::failure($request, PmsgCode::FIELD_MISSING, null, [
                ['field' => 'gatewaySerialNumbers,inverterSerialNumbers', 'code' => PmsgCode::FIELD_MISSING, 'message' => 'At least one serial number list must be present and non-empty'],
            ]);
        }

        // Max 5,000 serials total — PMSG-1206
        if (count($gateways) + count($inverters) > config('pmsgmby.max_verify_serials', 5000)) {
            return Responder::failure($request, PmsgCode::TOO_MANY_ITEMS);
        }

        $includeMetadata = $body['includeMetadata'] ?? false;

        return Responder::success($request, [
            'gateways'  => $this->verifySerials($gateways, 'gateway', $includeMetadata),
            'inverters' => $this->verifySerials($inverters, 'inverter', $includeMetadata),
        ], 'Verification completed');
    }

    private function verifySerials(array $serials, string $kind, bool $includeMetadata): array
    {
        if (!$serials) {
            return [];
        }

        // Normalise submitted serials, then one lookup for the whole batch.
        $normalized = array_map(fn ($s) => OemDevice::normalizeSerial(is_string($s) ? $s : ''), $serials);
        $column     = $kind === 'gateway' ? 'normalized_gateway_serial' : 'normalized_serial';

        $found = OemDevice::whereIn($column, array_filter($normalized))
            ->get()
            ->keyBy($column);

        $results = [];
        foreach ($serials as $i => $submitted) {
            $norm = $normalized[$i];

            // Empty or >50 chars after normalisation — INVALID_FORMAT (Section 6.3)
            if (!is_string($submitted) || $norm === '' || strlen($norm) > 50) {
                $results[] = [
                    'requestedSerialNumber' => is_scalar($submitted) ? (string) $submitted : '',
                    'serialNumber'          => null,
                    'verificationStatus'    => 'INVALID_FORMAT',
                    'metadata'              => null,
                ];
                continue;
            }

            $device = $found->get($norm);

            $results[] = [
                'requestedSerialNumber' => (string) $submitted,
                'serialNumber'          => $device
                    ? ($kind === 'gateway' ? $device->gateway_serial : $device->serial)
                    : null,
                'verificationStatus'    => $device ? 'VERIFIED' : 'NOT_FOUND',
                'metadata'              => ($device && $includeMetadata) ? $this->metadata($device, $kind) : null,
            ];
        }

        return $results;
    }

    /**
     * Metadata block — Spec Section 6.3.
     */
    private function metadata(OemDevice $d, string $kind): array
    {
        $ts = fn ($dt) => $dt ? $dt->copy()->setTimezone('Asia/Kolkata')->format('Y-m-d\TH:i:s+05:30') : null;

        return [
            'plantName'             => $d->plant_name,
            'address'               => $d->address,
            'latitude'              => $d->latitude !== null ? (float) $d->latitude : null,
            'longitude'             => $d->longitude !== null ? (float) $d->longitude : null,
            'gatewaySerialNumber'   => $d->gateway_serial ?: $d->serial,
            'gatewayMacId'          => null,
            'imei'                  => $d->connectivity_type === 'M2M_SIM' ? $d->imei : null,
            'model'                 => $d->model,
            'hardwareVersion'       => null,
            'firmwareVersion'       => $d->firmware_version,
            'firstCommunicationAt'  => $ts($d->first_communication_at),
            'lastCommunicationAt'   => $ts($d->last_communication_at),
            'connectivityType'      => $d->connectivity_type,
            'ratedCapacityKw'       => $kind === 'inverter' && $d->rated_capacity_kw !== null
                ? (float) $d->rated_capacity_kw
                : null,
        ];
    }
}
