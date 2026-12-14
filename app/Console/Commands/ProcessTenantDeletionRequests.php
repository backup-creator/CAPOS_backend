<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\TenantAuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProcessTenantDeletionRequests extends Command
{
    protected $signature = 'saas:process-deletions';

    protected $description = 'Finalize tenant deletion requests after the recovery period.';

    public function handle(TenantAuditLogger $audit): int
    {
        $tenants = Tenant::query()
            ->where('status', 'pending_deletion')
            ->whereNotNull('deletion_requested_at')
            ->where('deletion_requested_at', '<=', now()->subDays(30))
            ->get();

        foreach ($tenants as $tenant) {
            $paths = DB::table('products')->where('tenant_id', $tenant->id)->whereNotNull('image_path')->pluck('image_path')->all();
            $settings = DB::table('store_settings')->where('tenant_id', $tenant->id)->value('payment_config');
            $paymentConfig = is_array($settings) ? $settings : json_decode($settings ?? '[]', true);
            foreach (['gcash_qr_path', 'maya_qr_path', 'bank_transfer_qr_path'] as $key) {
                if (! empty($paymentConfig[$key])) {
                    $paths[] = $paymentConfig[$key];
                }
            }
            Storage::disk('public')->delete(array_values(array_unique($paths)));

            DB::transaction(function () use ($tenant, $audit): void {
                $audit->record('tenant.deletion_finalized', $tenant->id, null, ['sales_retained' => true]);

                DB::table('store_settings')->where('tenant_id', $tenant->id)->update([
                    'store_name' => 'Deleted workspace',
                    'store_address' => null,
                    'contact_number' => null,
                ]);
                DB::table('users')->where('tenant_id', $tenant->id)->orderBy('id')->get()->each(function ($user): void {
                    DB::table('users')->where('id', $user->id)->update([
                        'name' => 'Deleted user',
                        'email' => 'deleted+'.Str::uuid().'@example.invalid',
                        'password' => Hash::make(Str::random(48)),
                        'pin_hash' => null,
                        'is_active' => false,
                        'updated_at' => now(),
                    ]);
                });
                DB::table('customers')->where('tenant_id', $tenant->id)->orderBy('id')->get()->each(function ($customer): void {
                    DB::table('customers')->where('id', $customer->id)->update([
                        'name' => 'Deleted customer',
                        'phone' => 'deleted-'.Str::uuid(),
                        'stamps_balance' => 0,
                        'lifetime_stamps' => 0,
                        'points_balance' => 0,
                        'lifetime_points' => 0,
                        'total_visits' => 0,
                        'updated_at' => now(),
                    ]);
                });
                DB::table('loyalty_programs')->where('tenant_id', $tenant->id)->update([
                    'is_enabled' => false,
                    'updated_at' => now(),
                ]);
                $tenant->update(['status' => 'deleted', 'name' => 'Deleted workspace', 'storage_used_bytes' => 0]);
                $tenant->delete();
            });
        }

        $this->info('Finalized '.$tenants->count().' tenant deletion request(s).');

        return self::SUCCESS;
    }
}
