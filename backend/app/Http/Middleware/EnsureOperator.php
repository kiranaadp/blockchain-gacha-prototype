<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOperator
{
    public function handle(Request $request, Closure $next): Response
    {
        $role = strtoupper((string) ($request->user()?->role ?? 'PLAYER'));
        if (! in_array($role, ['OPERATOR', 'ADMIN'], true)) {
            return response()->json([
                'error' => [
                    'code' => 'NOT_AUTHORIZED',
                    'message' => 'Operator or admin role is required for this endpoint.',
                ],
            ], 403);
        }

        return $next($request);
    }
}
