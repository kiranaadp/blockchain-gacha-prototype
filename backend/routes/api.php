<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ConfigController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\MidtransWebhookController;
use App\Http\Controllers\Api\V1\OperatorDispenseController;
use App\Http\Controllers\Api\V1\PullController;
use App\Http\Controllers\Api\V1\TopupController;
use App\Http\Controllers\Api\V1\WalletController;
use App\Http\Middleware\AuthenticateDevice;
use App\Http\Middleware\EnsureOperator;
use App\Models\GachaConfig;
use App\Models\Machine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', function () {
        DB::select('SELECT 1');
        $activeConfig = GachaConfig::query()
            ->where('local_status', 'ACTIVE')
            ->orderByDesc('config_version')
            ->first(['config_version', 'config_hash']);

        return response()->json([
            'status' => 'ok',
            'database' => DB::connection()->getDatabaseName(),
            'active_config_version' => $activeConfig?->config_version,
            'active_config_hash' => $activeConfig?->config_hash,
        ]);
    });

    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/webhooks/midtrans', [MidtransWebhookController::class, 'handle']);
    Route::get('/configs/active', [ConfigController::class, 'active']);
    Route::get('/machines', function () {
        $machines = Machine::query()
            ->where('status', 'ACTIVE')
            ->orderBy('machine_code')
            ->get(['machine_code', 'name', 'status', 'last_seen_at']);

        return response()->json([
            'data' => $machines,
        ]);
    });
    Route::get('/pulls/{pull_id}/audit', [PullController::class, 'audit']);

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/me', [AuthController::class, 'me']);
        Route::get('/me/signers/challenge', [AuthController::class, 'signerChallenge']);
        Route::post('/me/signers', [AuthController::class, 'linkSigner']);
        Route::get('/wallet', [WalletController::class, 'show']);
        Route::get('/topups', [TopupController::class, 'index']);
        Route::post('/topups', [TopupController::class, 'store']);
        Route::get('/topups/{order_id}', [TopupController::class, 'show']);
        Route::get('/pulls', [PullController::class, 'index']);
        Route::post('/pulls/prepare', [PullController::class, 'prepare']);
        Route::post('/pulls/{pull_id}/confirm', [PullController::class, 'confirm']);
        Route::get('/pulls/{pull_id}', [PullController::class, 'show']);
    });

    Route::prefix('device/v1')
        ->middleware(AuthenticateDevice::class)
        ->group(function (): void {
            Route::post('/machines/{code}/sessions', [DeviceController::class, 'createSession']);
            Route::post('/dispense/{dispense_id}/status', [DeviceController::class, 'reportDispenseStatus']);
        });

    Route::prefix('operator')
        ->middleware(['auth:sanctum', EnsureOperator::class])
        ->group(function (): void {
            Route::get('/dispense-jobs', [OperatorDispenseController::class, 'index']);
            Route::post('/dispense-jobs/{dispense_id}/reconcile', [OperatorDispenseController::class, 'reconcile']);
        });
});
