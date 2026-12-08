<?php

namespace App\Http\Controllers\Pmsg;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

abstract class PmsgBaseController extends Controller
{
    /**
     * Decoded JSON body, or null when the body cannot be parsed (PMSG-1207).
     * Laravel only populates $request->json() for valid JSON, so the raw
     * body is decoded here to detect malformed input explicitly.
     */
    protected function decodedBody(Request $request): ?array
    {
        $raw = trim((string) $request->getContent());

        if ($raw === '') {
            return [];
        }

        $data = json_decode($raw, true);

        return is_array($data) ? $data : null;
    }

    /**
     * Body was sent but could not be parsed as a JSON object.
     */
    protected function isMalformedBody(Request $request): bool
    {
        return $this->decodedBody($request) === null;
    }
}
