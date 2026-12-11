<?php

namespace App\Console\Commands;

use App\Models\SubscriptionPlan;
use Illuminate\Console\Command;

class CaposSyncPlans extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'capos:sync-plans';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Synchronize the configured CAPOS subscription plans.';

    public function handle(): int
    {
        $count = 0;
        foreach (config('capos_plans', []) as $code => $definition) {
            SubscriptionPlan::updateOrCreate(
                ['code' => $code],
                [
                    'name' => $definition['name'],
                    'monthly_price_centavos' => $definition['monthly_price_centavos'],
                    'annual_price_centavos' => $definition['annual_price_centavos'],
                    'trial_days' => $definition['trial_days'],
                    'limits_json' => $definition['limits'],
                    'features_json' => $definition['features'],
                    'sla_target' => $definition['sla_target'],
                    'support_tier' => $definition['support_tier'],
                    'is_active' => true,
                ],
            );
            $count++;
        }

        $this->info("Synchronized {$count} subscription plans.");

        return self::SUCCESS;
    }
}
