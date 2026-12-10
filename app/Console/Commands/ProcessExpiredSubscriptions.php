<?php

namespace App\Console\Commands;

use App\Services\SubscriptionLifecycleService;
use Illuminate\Console\Command;

class ProcessExpiredSubscriptions extends Command
{
    protected $signature = 'saas:process-subscriptions';

    protected $description = 'Process expired trials, billing grace periods, and scheduled cancellations.';

    public function handle(SubscriptionLifecycleService $lifecycle): int
    {
        $this->info('Processed '.$lifecycle->processExpired().' subscription(s).');

        return self::SUCCESS;
    }
}
