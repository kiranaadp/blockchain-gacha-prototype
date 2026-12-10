<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\GachaConfig;
use Illuminate\Http\JsonResponse;

class ConfigController extends Controller
{
    public function active(): JsonResponse
    {
        $config = GachaConfig::query()
            ->where('local_status', 'ACTIVE')
            ->orderByDesc('config_version')
            ->first();

        if (! $config) {
            return response()->json([
                'error' => [
                    'code' => 'RESOURCE_NOT_FOUND',
                    'message' => 'No active gacha configuration found.',
                ],
            ], 404);
        }

        return response()->json([
            'data' => [
                'config_version' => $config->config_version,
                'config_hash' => $config->config_hash,
                'manifest_hash' => $config->manifest_hash,
                'manifest_uri' => $config->manifest_uri,
                'manifest_canonical' => $config->manifest_canonical,
                'manifest_json' => $config->manifest_json,
                'total_weight' => $config->total_weight,
                'local_status' => $config->local_status,
                'activated_at' => $config->activated_at?->toIso8601String(),
            ],
        ]);
    }
}
