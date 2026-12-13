<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Services\Csv\InventoryCsvService;
use App\Services\Csv\SalesCsvService;
use App\Services\StoreInventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CsvInterchangeTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_export_has_exact_header_bom_and_crlf(): void
    {
        $tenantId = (int) DB::table('tenants')->where('slug', 'standard-demo')->value('id');
        $store = Store::query()->where('tenant_id', $tenantId)->orderBy('id')->firstOrFail();
        $csv = app(InventoryCsvService::class)->export(
            $tenantId,
            $store,
            app(StoreInventoryService::class),
        );

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("\r\n", $csv);
        $this->assertStringStartsWith(
            "\xEF\xBB\xBFsku,barcode,name,category,selling_price,stock_qty,track_inventory,is_sc_pwd_eligible,variants_json,cost_price,reorder_level",
            $csv,
        );
    }

    public function test_inventory_import_rejects_duplicate_and_malformed_csv(): void
    {
        $service = app(InventoryCsvService::class);
        $header = implode(',', InventoryCsvService::HEADER);
        try {
            $service->parse($header."\r\nAbC,,\"Bad,Name\",,10.00,1,1,0,\"{}\",5.00,2\r\nabc,,Duplicate,,11.00,1,1,0,\"{}\",6.00,2");
            $this->fail('Duplicate SKU should be rejected.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
        try {
            $service->parse($header."\r\n\"unclosed");
            $this->fail('Malformed quote should be rejected.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_sales_export_has_exact_15_column_header(): void
    {
        $tenantId = (int) DB::table('tenants')->where('slug', 'standard-demo')->value('id');
        $csv = app(SalesCsvService::class)->export($tenantId, null, null, null);

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("\r\n", $csv);
        $header = 'sale_id,shift_id,created_at,status,tax_regime,gross_amount,sc_pwd_discount,promo_discount,vat_exempt_sales,vat_amount,net_amount,cash_applied,ewallet_amount,refunded_amount,sc_pwd_id';
        $this->assertStringStartsWith("\xEF\xBB\xBF".$header, $csv);
    }
}
