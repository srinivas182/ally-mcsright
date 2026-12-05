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
        $data = $request->validate(['state' => ['required', 'string', 'size:2', 'alpha'], 'number' => ['required', 'string', 'max:40']]);
        $name = ServiceVerifier::nameOnFile((string) $data['state'], (string) $data['number']);

        return response()->json($name === null ? ['found' => false] : ['found' => true] + $name)->header('Cache-Control', 'no-store');
    }
}
