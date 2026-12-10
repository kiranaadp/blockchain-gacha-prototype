<?php

namespace App\Console\Commands;

use App\Services\BlockchainOutboxService;
use Illuminate\Console\Command;

class OutboxProcessChainCommand extends Command
{
    protected $signature = 'outbox:process-chain {--limit=25 : Maximum pending outbox messages to process}';

    protected $description = 'Relay pending SUBMIT_DRAW_ONCHAIN and RECORD_REFUND_ONCHAIN outbox messages to GachaAuditDraw';

    public function handle(BlockchainOutboxService $outbox): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $stats = $outbox->processPendingMessages($limit);

        $this->info("Processed {$stats['processed']} chain outbox message(s); failed={$stats['failed']}.");

        return $stats['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
