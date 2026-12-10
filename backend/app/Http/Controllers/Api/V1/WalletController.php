<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WalletController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $wallet = Wallet::query()->firstOrCreate(
            ['user_id' => $user->id, 'currency' => 'IDR'],
            ['available_balance' => 0, 'reserved_balance' => 0, 'version' => 0],
        );

        $entries = $wallet->ledgerEntries()
            ->orderByDesc('id')
            ->limit(25)
            ->get()
            ->map(fn (WalletLedger $entry) => [
                'id' => $entry->id,
                'entry_type' => $entry->entry_type,
                'reference_type' => $entry->reference_type,
                'reference_id' => $entry->reference_id,
                'amount' => $entry->amount,
                'available_delta' => $entry->available_delta,
                'reserved_delta' => $entry->reserved_delta,
                'created_at' => $entry->created_at?->toIso8601String(),
            ]);

        return response()->json([
            'data' => [
                'currency' => $wallet->currency,
                'available_balance' => $wallet->available_balance,
                'reserved_balance' => $wallet->reserved_balance,
                'version' => $wallet->version,
                'recent_ledger' => $entries,
            ],
        ]);
    }
}
