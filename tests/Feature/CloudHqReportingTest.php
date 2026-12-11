<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\Tenant;
use App\Services\Reporting\CloudHqReportingService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

class CloudHqReportingTest extends TestCase
{
    use RefreshDatabase;

    public function test_reporting_separates_net_sales_drawer_tenders_profit_and_stock(): void
    {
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
}
