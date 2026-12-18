<?php

namespace NextDeveloper\Flow\Console\Commands;

use Illuminate\Console\Command;
use NextDeveloper\Flow\Services\ItemBlockService;

/**
 * Notifies the owner (and the pipeline's responsible person) of cards that stayed blocked longer than the
 * pipeline's blocked_alert_hours. Once per blocked period. Schedule it hourly.
 */
class AlertBlockedItemsCommand extends Command
{
    protected $signature = 'flow:alert-blocked-items';

    protected $description = 'Notify owners of cards blocked longer than their pipeline blocked_alert_hours (once per blocked period)';

    public function handle(): int
    {
        $this->info('Blocked-too-long notifications created: ' . ItemBlockService::alertOverdue());

        return self::SUCCESS;
    }
}
