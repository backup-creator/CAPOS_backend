<?php

namespace App\Console\Commands;

use App\Services\SaaS\SubscriptionLifecycleService;
use Illuminate\Console\Command;

class CaposProcessSubscriptions extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'capos:process-subscriptions';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Process subscription trials, grace periods, and scheduled cancellations.';

    public function handle(SubscriptionLifecycleService $lifecycle): int
    {
        $counts = $lifecycle->process();
        $this->info(
            "Processed {$counts['trials_expired']} trial(s), "
            ."{$counts['grace_periods_expired']} grace period(s), and "
            ."{$counts['cancellations_processed']} cancellation(s).",
        );

        return self::SUCCESS;
    }
}
