<?php

namespace App\Console\Commands;

use App\Services\BlockchainOutboxService;
use Illuminate\Console\Command;

class ChainSyncDrawsCommand extends Command
{
    protected $signature = 'chain:sync-draws {--limit=25 : Maximum pending VRF draw records to poll}';

    protected $description = 'Sync pending VRF v2.5 draws from GachaAuditDraw and enqueue MQTT dispense or refund jobs';

    public function handle(BlockchainOutboxService $outbox): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $stats = $outbox->syncPendingDraws($limit);

        $this->info(
            "Synced draws: fulfilled={$stats['fulfilled']}, cancelled={$stats['cancelled']}, pending={$stats['pending']}."
        );

        return self::SUCCESS;
    }
}
