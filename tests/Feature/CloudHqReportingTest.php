<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleRefund;
use App\Models\Shift;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\Reporting\CloudHqReportingService;
use App\Services\StoreInventoryService;
use App\Services\TenantWorkspaceService;
use App\Support\TenantContext;
use Carbon\CarbonInterface;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class CloudHqReportingTest extends TestCase
{
    use RefreshDatabase;

    public function test_reporting_separates_net_sales_drawer_tenders_profit_and_stock(): void
    {
        $this->seed(DatabaseSeeder::class);
        $tenant = Tenant::query()->where('slug', 'standard-demo')->firstOrFail();
        app(TenantContext::class)->set((int) $tenant->id);
        $this->artisan('capos:backfill-v15')->assertExitCode(0);
        $store = Store::query()->where('tenant_id', $tenant->id)->firstOrFail();

        $summary = app(CloudHqReportingService::class)->summary(
            (int) $tenant->id,
            $store->store_uuid,
            null,
            null,
        );

        $this->assertArrayHasKey('net_sales_centavos', $summary);
        $this->assertArrayHasKey('physical_drawer', $summary);
        $this->assertArrayHasKey('non_cash_tenders', $summary);
        $this->assertArrayHasKey('ginansya', $summary);
        $this->assertArrayHasKey('low_stock', $summary);
        $this->assertArrayHasKey('tax_summary', $summary);
    }

    public function test_cross_tenant_store_uuid_is_not_read_by_reporting_service(): void
    {
        $this->seed(DatabaseSeeder::class);
        $standard = Tenant::query()->where('slug', 'standard-demo')->firstOrFail();
        $free = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
        app(TenantContext::class)->set((int) $standard->id);
        $this->artisan('capos:backfill-v15')->assertExitCode(0);
        $freeStoreUuid = DB::table('stores')->where('tenant_id', $free->id)->value('store_uuid');
        if (! $freeStoreUuid) {
            app(TenantContext::class)->set((int) $free->id);
            $this->artisan('capos:backfill-v15')->assertExitCode(0);
            $freeStoreUuid = DB::table('stores')->where('tenant_id', $free->id)->value('store_uuid');
        }

        $this->expectException(NotFoundHttpException::class);
        app(CloudHqReportingService::class)->summary(
            (int) $standard->id,
            (string) $freeStoreUuid,
            null,
            null,
        );
    }

    public function test_low_stock_alerts_follow_the_selected_branch_and_identify_each_branch_in_all_branch_reports(): void
    {
        $this->seed(DatabaseSeeder::class);
        $tenant = Tenant::query()->where('slug', 'premium-demo')->firstOrFail();
        app(TenantContext::class)->set((int) $tenant->id);
        $primaryStore = Store::query()->where('tenant_id', $tenant->id)->orderBy('id')->firstOrFail();
        $branch = Store::create([
            'tenant_id' => $tenant->id,
            'store_uuid' => (string) Str::uuid(),
            'name' => 'Branch Report Test',
            'tax_regime' => 'NON_VAT',
        ]);
        $product = Product::create([
            'name' => 'Branch-specific low stock',
            'selling_price' => 25,
            'stock_qty' => 10,
            'track_inventory' => true,
            'reorder_level' => 2,
        ]);
        $inventory = app(StoreInventoryService::class);
        $inventory->change($product, $branch, 0);
        $reporting = app(CloudHqReportingService::class);

        $branchReport = $reporting->summary((int) $tenant->id, $branch->store_uuid, null, null);
        $primaryReport = $reporting->summary((int) $tenant->id, $primaryStore->store_uuid, null, null);
        $allBranchesReport = $reporting->summary((int) $tenant->id, null, null, null);
        $branchAlert = collect($branchReport['low_stock'])->firstWhere('id', $product->id);
        $primaryAlert = collect($primaryReport['low_stock'])->firstWhere('id', $product->id);
        $allBranchesAlert = collect($allBranchesReport['low_stock'])->firstWhere('id', $product->id);

        $this->assertNotNull($branchAlert);
        $this->assertSame('Branch Report Test', $branchAlert['store_name']);
        $this->assertNull($primaryAlert);
        $this->assertNotNull($allBranchesAlert);
        $this->assertSame('Branch Report Test', $allBranchesAlert['store_name']);
    }

    public function test_analytics_charts_show_completed_sales_less_refunds_by_day_and_branch(): void
    {
        $this->seed(DatabaseSeeder::class);
        $tenant = Tenant::query()->where('slug', 'premium-demo')->firstOrFail();
        $admin = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
        app(TenantContext::class)->set((int) $tenant->id);
        $this->artisan('capos:backfill-v15')->assertExitCode(0);
        $mainStore = Store::query()->where('tenant_id', $tenant->id)->orderBy('id')->firstOrFail();
        $branch = Store::create([
            'tenant_id' => $tenant->id,
            'store_uuid' => (string) Str::uuid(),
            'name' => 'Analytics Branch',
            'tax_regime' => 'NON_VAT',
        ]);
        $today = today()->setDate(2001, 5, 2);
        $yesterday = $today->copy()->subDay();
        $this->createSale($tenant, $admin, $mainStore, 10000, $today);
        $this->createSale($tenant, $admin, $branch, 20000, $today);
        $this->createSale($tenant, $admin, $mainStore, 30000, $yesterday);
        SaleRefund::create([
            'id' => (string) Str::uuid(),
            'store_id' => $branch->id,
            'store_uuid' => $branch->store_uuid,
            'original_sale_id' => 'analytics-original-sale',
            'refund_shift_id' => 'analytics-refund-shift',
            'total_refund_centavos' => 5000,
            'reason' => 'Analytics test refund',
            'authorized_by_user_id' => $admin->id,
            'authorized_by_role' => 'tenant_admin',
            'created_at' => $today->copy()->setTime(15, 0),
        ]);

        $summary = app(CloudHqReportingService::class)->summary(
            (int) $tenant->id,
            null,
            $yesterday->toDateString(),
            $today->toDateString(),
        );

        $todayTrend = collect($summary['analytics']['trend'])->firstWhere('date', $today->toDateString());
        $mainBranch = collect($summary['analytics']['stores'])->firstWhere('store_uuid', $mainStore->store_uuid);
        $analyticsBranch = collect($summary['analytics']['stores'])->firstWhere('store_uuid', $branch->store_uuid);
        expect($todayTrend['net_sales_centavos'])->toBe(25000)
            ->and($todayTrend['transactions'])->toBe(2)
            ->and($mainBranch['net_sales_centavos'])->toBe(40000)
            ->and($mainBranch['transactions'])->toBe(2)
            ->and($analyticsBranch['net_sales_centavos'])->toBe(15000)
            ->and($analyticsBranch['transactions'])->toBe(1);
    }

    public function test_portfolio_analytics_only_aggregates_workspaces_owned_by_the_authenticated_admin(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
        $root = Tenant::query()->findOrFail($admin->homeTenantId());
        TenantSubscription::query()->where('tenant_id', $root->id)->update([
            'plan_code' => 'cloud_premium',
            'status' => 'active',
        ]);
        app(TenantContext::class)->set((int) $root->id);
        $this->artisan('capos:backfill-v15')->assertExitCode(0);
        $child = app(TenantWorkspaceService::class)->create($admin, 'Portfolio Coffee', 'cafe');
        $rootStore = Store::query()->where('tenant_id', $root->id)->firstOrFail();
        $childStore = Store::query()->where('tenant_id', $child->id)->firstOrFail();
        $analyticsDay = today()->setDate(2001, 5, 2);
        $this->createSale($root, $admin, $rootStore, 10000, $analyticsDay);
        $this->createSale($child, $admin, $childStore, 20000, $analyticsDay);

        $foreignAdmin = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
        $foreignTenant = Tenant::query()->findOrFail($foreignAdmin->homeTenantId());
        app(TenantContext::class)->set((int) $foreignTenant->id);
        $this->artisan('capos:backfill-v15')->assertExitCode(0);
        $foreignStore = Store::query()->where('tenant_id', $foreignTenant->id)->firstOrFail();
        $this->createSale($foreignTenant, $foreignAdmin, $foreignStore, 99000, $analyticsDay);

        $token = $admin->createToken('portfolio-analytics')->plainTextToken;
        app(TenantContext::class)->set(null);
        $response = $this->withToken($token)->getJson('/api/reports/cloud-hq/portfolio?from='.$analyticsDay->toDateString().'&to='.$analyticsDay->toDateString());

        $response->assertOk()
            ->assertJsonPath('data.portfolio.businesses.0.name', $root->name)
            ->assertJsonPath('data.portfolio.businesses.0.net_sales_centavos', 10000)
            ->assertJsonPath('data.portfolio.businesses.1.name', $child->name)
            ->assertJsonPath('data.portfolio.businesses.1.net_sales_centavos', 20000)
            ->assertJsonPath('data.portfolio.trend.0.net_sales_centavos', 30000);
        expect(collect($response->json('data.portfolio.businesses'))->pluck('tenant_id')->all())
            ->not->toContain($foreignTenant->id);
    }

    public function test_portfolio_analytics_is_forbidden_to_non_admin_staff(): void
    {
        $this->seed(DatabaseSeeder::class);
        $cashier = User::withoutGlobalScopes()->where('email', 'free.cashier@posdemo.test')->firstOrFail();
        TenantSubscription::query()->where('tenant_id', $cashier->homeTenantId())->update([
            'plan_code' => 'cloud_premium',
            'status' => 'active',
        ]);
        $token = $cashier->createToken('restricted-portfolio-analytics')->plainTextToken;

        $this->withToken($token)
            ->getJson('/api/reports/cloud-hq/portfolio')
            ->assertForbidden();
    }

    private function createSale(
        Tenant $tenant,
        User $cashier,
        Store $store,
        int $netCentavos,
        CarbonInterface $soldAt,
    ): Sale {
        return app(TenantContext::class)->run((int) $tenant->id, function () use (
            $cashier,
            $store,
            $netCentavos,
            $soldAt,
        ): Sale {
            $shift = Shift::create([
                'uuid' => (string) Str::uuid(),
                'cashier_id' => $cashier->id,
                'store_id' => $store->id,
                'opened_at' => $soldAt,
                'opening_cash' => 0,
                'status' => 'open',
            ]);

            return Sale::create([
                'uuid' => (string) Str::uuid(),
                'shift_id' => $shift->id,
                'cashier_id' => $cashier->id,
                'store_id' => $store->id,
                'order_number' => (string) Str::uuid(),
                'subtotal' => $netCentavos / 100,
                'grand_total' => $netCentavos / 100,
                'net_centavos' => $netCentavos,
                'total_cost' => 0,
                'status' => 'completed',
                'sold_at' => $soldAt,
            ]);
        });
    }
}
