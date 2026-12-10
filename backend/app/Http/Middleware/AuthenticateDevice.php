<?php

namespace App\Http\Middleware;

use App\Models\Machine;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        $deviceAuth = trim((string) $request->header('X-Device-Auth', ''));
        $machineCode = (string) ($request->route('code') ?? $request->header('X-Device-Code', ''));

        if ($deviceAuth === '' || $machineCode === '') {
            return response()->json([
                'error' => [
                    'code' => 'UNAUTHENTICATED',
                    'message' => 'Missing device credentials (X-Device-Auth / machine code).',
                ],
            ], 401);
        }

        $machine = Machine::query()->where('machine_code', $machineCode)->first();
        if ($machine === null) {
            return response()->json([
                'error' => [
                    'code' => 'RESOURCE_NOT_FOUND',
                    'message' => 'Machine not found.',
                ],
            ], 404);
        }

        if ($machine->status !== 'ACTIVE') {
            return response()->json([
                'error' => [
                    'code' => 'NOT_AUTHORIZED',
                    'message' => 'Machine is not active.',
                ],
            ], 403);
        }

        $presentedHash = hash('sha256', $deviceAuth);
        if (! hash_equals(strtolower($machine->device_key_hash), $presentedHash)) {
            return response()->json([
                'error' => [
                    'code' => 'UNAUTHENTICATED',
                    'message' => 'Invalid device credentials.',
                ],
            ], 401);
        }

        $machine->forceFill(['last_seen_at' => now()])->save();
        $request->attributes->set('authenticated_machine', $machine);

        return $next($request);
    }
}
