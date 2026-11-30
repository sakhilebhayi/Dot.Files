<?php

namespace App\Console\Commands;

use App\Services\PrivacyRetention;
use Illuminate\Console\Command;

/**
 * Removes audit and notification records past their retention period (config/privacy.php, EA-4). The app also runs
 * this once a day from its own traffic, so no cron entry is needed (owner's cron order).
 */
class PruneRecords extends Command
{
    protected $signature = 'files:prune-records';

    protected $description = 'Remove audit and notification records past their retention period (POPIA)';

    public function handle(PrivacyRetention $retention): int
    {
        foreach ($retention->prune() as $type => $count) {
            $this->line(str_pad($type, 22).$count);
        }

        return self::SUCCESS;
    }
}
