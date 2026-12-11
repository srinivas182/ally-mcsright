<?php

declare(strict_types=1);

namespace Modules\Roster\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Roster\Verification\ServiceVerifier;

/**
 * Name check (Dec 2026): the sign-up and join forms show the name the state's license list gives for a license
 * number, so the person can see whether what they typed matches and use the license's name. Public records only
 * (name, no other details), and rate limited.
 */
final class LicenceNameController
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate(['state' => ['required', 'string', 'size:2', 'alpha'], 'number' => ['required', 'string', 'max:40'], 'kind' => ['nullable', 'in:person,firm']]);
        if (($data['kind'] ?? 'person') === 'firm') {
            // Dec 2026: a company license's name, for "your brokerage name must match your company license".
            $firm = ServiceVerifier::firmOnFile((string) $data['state'], (string) $data['number']);

            return response()->json($firm === null || $firm['name'] === null ? ['found' => false] : ['found' => true, 'name' => ServiceVerifier::firmDisplay($firm['name'])])
                ->header('Cache-Control', 'no-store');
        }
        $name = ServiceVerifier::nameOnFile((string) $data['state'], (string) $data['number']);

        return response()->json($name === null ? ['found' => false] : ['found' => true] + $name)->header('Cache-Control', 'no-store');
    }
}
