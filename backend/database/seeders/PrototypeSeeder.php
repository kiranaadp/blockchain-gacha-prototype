<?php

namespace Database\Seeders;

use App\Models\GachaConfig;
use App\Models\Machine;
use Illuminate\Database\Seeder;

class PrototypeSeeder extends Seeder
{
    public function run(): void
    {
        Machine::query()->updateOrCreate(
            ['machine_code' => 'GACHA-001'],
            [
                'name' => 'Prototype Gacha Machine #1',
                'status' => 'ACTIVE',
                'device_key_hash' => hash('sha256', 'dev-device-secret-gacha-001'),
            ],
        );

        $manifestCanonical = '{"version":1,"currency":"IDR","price_idr":10000,"prizes":[{"id":"PRIZE_COMMON","weight":70},{"id":"PRIZE_RARE","weight":25},{"id":"PRIZE_SSR","weight":5}]}';

        GachaConfig::query()->updateOrCreate(
            ['config_version' => 1],
            [
                'config_hash' => '0xf3d365b833a29a26289b98e22723722b4d8c3e65524ff7542d59bf',
                'manifest_hash' => '0x465d1794e0b339a62fe1bf091a35b8642ffd4c11011699352678ceb2af3c42f1',
                'manifest_uri' => 'https://example.invalid/gacha/manifest-v1.json',
                'manifest_canonical' => $manifestCanonical,
                'manifest_json' => json_decode($manifestCanonical, true, flags: JSON_THROW_ON_ERROR),
                'total_weight' => 100,
                'local_status' => 'ACTIVE',
                'proposed_at' => now(),
                'activated_at' => now(),
            ],
        );
    }
}
