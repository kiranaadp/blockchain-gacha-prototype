<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserSigner;
use App\Models\Wallet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:190', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
        ]);

        /** @var array{user: User, wallet: Wallet} $result */
        $result = DB::transaction(function () use ($validated): array {
            $user = User::query()->create([
                'public_id' => (string) Str::uuid(),
                'name' => $validated['name'],
                'email' => strtolower($validated['email']),
                'password' => $validated['password'],
                'status' => 'ACTIVE',
            ]);

            $wallet = Wallet::query()->create([
                'user_id' => $user->id,
                'currency' => 'IDR',
                'available_balance' => 0,
                'reserved_balance' => 0,
                'version' => 0,
            ]);

            return ['user' => $user, 'wallet' => $wallet];
        });

        $token = $result['user']->createToken('api-token')->plainTextToken;

        return response()->json([
            'data' => [
                'token' => $token,
                'user' => [
                    'public_id' => $result['user']->public_id,
                    'name' => $result['user']->name,
                    'email' => $result['user']->email,
                    'status' => $result['user']->status,
                ],
                'wallet' => [
                    'currency' => $result['wallet']->currency,
                    'available_balance' => $result['wallet']->available_balance,
                    'reserved_balance' => $result['wallet']->reserved_balance,
                ],
            ],
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::query()->where('email', strtolower($validated['email']))->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            return response()->json([
                'error' => [
                    'code' => 'UNAUTHENTICATED',
                    'message' => 'Invalid email or password.',
                ],
            ], 401);
        }

        if ($user->status !== 'ACTIVE') {
            return response()->json([
                'error' => [
                    'code' => 'NOT_AUTHORIZED',
                    'message' => 'User account is not active.',
                ],
            ], 403);
        }

        $token = $user->createToken('api-token')->plainTextToken;

        return response()->json([
            'data' => [
                'token' => $token,
                'user' => [
                    'public_id' => $user->public_id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'status' => $user->status,
                ],
            ],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user()->load('signers');

        return response()->json([
            'data' => [
                'public_id' => $user->public_id,
                'name' => $user->name,
                'email' => $user->email,
                'status' => $user->status,
                'signers' => $user->signers->map(fn (UserSigner $s) => [
                    'chain_id' => $s->chain_id,
                    'signer_address' => $s->signer_address,
                    'auth_method' => $s->auth_method,
                    'is_primary' => $s->is_primary,
                    'verified_at' => $s->verified_at?->toIso8601String(),
                ])->values(),
            ],
        ]);
    }

    public function linkSigner(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'chain_id' => ['required', 'integer', 'min:1'],
            'signer_address' => ['required', 'string', 'regex:/^0x[0-9a-fA-F]{40}$/'],
            'auth_method' => ['sometimes', 'string', Rule::in(['TEST_EOA', 'EMBEDDED', 'PASSKEY'])],
            'is_primary' => ['sometimes', 'boolean'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $normalizedAddress = strtolower($validated['signer_address']);

        $existingOwner = UserSigner::query()
            ->where('chain_id', $validated['chain_id'])
            ->where('signer_address', $normalizedAddress)
            ->first();

        if ($existingOwner && $existingOwner->user_id !== $user->id) {
            return response()->json([
                'error' => [
                    'code' => 'IDEMPOTENCY_CONFLICT',
                    'message' => 'Signer address is already linked to another user on this chain.',
                ],
            ], 409);
        }

        $signer = UserSigner::query()->updateOrCreate(
            [
                'chain_id' => (int) $validated['chain_id'],
                'signer_address' => $normalizedAddress,
            ],
            [
                'user_id' => $user->id,
                'auth_method' => $validated['auth_method'] ?? 'TEST_EOA',
                'is_primary' => $validated['is_primary'] ?? true,
                'verified_at' => now(),
            ],
        );

        return response()->json([
            'data' => [
                'chain_id' => $signer->chain_id,
                'signer_address' => $signer->signer_address,
                'auth_method' => $signer->auth_method,
                'is_primary' => $signer->is_primary,
                'verified_at' => $signer->verified_at?->toIso8601String(),
            ],
        ], 201);
    }
}
