<?php

namespace App\Services;

use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Support\StoreArchetypes;
use App\Support\TenantContext;
use Illuminate\Support\Str;

class TenantProvisioner
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    /**
     * @param  list<string>  $enabledModules
     */
    public function provisionPrimaryStore(
        Tenant $tenant,
        string $storeName,
        string $storeMode,
        array $enabledModules,
    ): Store {
        return $this->tenantContext->run((int) $tenant->id, function () use (
            $tenant,
            $storeName,
            $storeMode,
            $enabledModules,
        ): Store {
            $allowNegativeStock = StoreArchetypes::defaultAllowNegativeStock($storeMode);
            $store = Store::create([
                'tenant_id' => $tenant->id,
                'store_uuid' => (string) Str::uuid(),
                'name' => $storeName,
                'tax_regime' => 'NON_VAT',
                'vat_rate' => 12,
                'vat_registered' => false,
                'allow_negative_stock' => $allowNegativeStock,
                'require_pin_for_line_void' => false,
            ]);

            $this->ensureStoreSettings($tenant, $storeName, $storeMode, $enabledModules);

            return $store;
        });
    }

    /**
     * @param  list<string>|null  $enabledModules
     */
    public function ensureStoreSettings(
        Tenant $tenant,
        ?string $storeName = null,
        ?string $storeMode = null,
        ?array $enabledModules = null,
    ): StoreSetting {
        return $this->tenantContext->run((int) $tenant->id, function () use (
            $tenant,
            $storeName,
            $storeMode,
            $enabledModules,
        ): StoreSetting {
            $mode = $storeMode ?? $tenant->store_mode;

            return StoreSetting::query()->firstOrCreate(
                ['tenant_id' => $tenant->id],
                [
                    'store_name' => $storeName ?: $tenant->name,
                    'store_mode' => $mode,
                    'enabled_modules' => $enabledModules ?? StoreArchetypes::modulesForPreset($mode),
                    'receipt_footer' => 'THIS IS NOT AN OFFICIAL RECEIPT / SALES INVOICE - FOR INTERNAL USE ONLY',
                    'receipt_header_note' => null,
                    'receipt_address' => null,
                    'receipt_contact' => null,
                    'receipt_tin' => null,
                    'receipt_footer_note' => 'Thank you for supporting local!',
                    'receipt_paper_width' => '58mm',
                    'payment_config' => [
                        'cash' => ['enabled' => true],
                        'gcash' => ['enabled' => true],
                        'maya' => ['enabled' => false],
                        'bank_transfer' => ['enabled' => false],
                    ],
                    'allow_negative_stock' => StoreArchetypes::defaultAllowNegativeStock($mode),
                    'require_pin_for_line_void' => false,
                    'vat_registered' => false,
                    'vat_rate' => 12,
                    'theme_key' => 'default',
                ],
            );
        });
    }
}
