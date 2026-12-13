<?php

namespace App\Support;

use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use App\Services\StoreAccessService;

class MobileApiPayload
{
    public function identity(
        User $user,
        Tenant $tenant,
        EntitlementService $entitlements,
        StoreAccessService $storeAccess,
    ): array {
        $settings = StoreSetting::query()->first();
        $availableModules = $entitlements->availableModules($tenant);
        $configuredModules = $settings?->enabled_modules
            ?? StoreArchetypes::modulesForPreset($tenant->store_mode);

        return [
            'user' => $user->only(['id', 'name', 'email', 'role']),
            'stores' => $storeAccess->storesFor($user)
                ->orderBy('id')
                ->get(['store_uuid', 'name'])
                ->map(fn (Store $store): array => [
                    'store_uuid' => $store->store_uuid,
                    'name' => $store->name,
                ])
                ->all(),
            'tenant' => [
                'id' => $tenant->id,
                'uuid' => $tenant->uuid,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'status' => $tenant->status,
                'store_archetype' => $tenant->store_mode,
            ],
            'entitlements' => [
                'plan' => $entitlements->planFor($tenant)->only(['id', 'name', 'slug']),
                'available_modules' => $availableModules,
                'enabled_modules' => array_values(array_intersect($configuredModules, $availableModules)),
                'archetype_modules' => StoreArchetypes::modulesForPreset($tenant->store_mode),
            ],
            'store_settings' => [
                'allow_negative_stock' => $settings?->allow_negative_stock
                    ?? StoreArchetypes::defaultAllowNegativeStock($tenant->store_mode),
                'require_pin_for_line_void' => $settings?->require_pin_for_line_void ?? false,
                'vat_registered' => $settings?->vat_registered ?? false,
                'vat_rate' => $settings?->vat_rate ?? '12.00',
                'payment_config' => collect($settings?->payment_config ?? [])
                    ->only(['cash', 'gcash', 'maya', 'bank_transfer'])
                    ->map(fn ($method): array => [
                        'enabled' => is_array($method) && (bool) ($method['enabled'] ?? false),
                    ])
                    ->all(),
                'updated_at' => $settings?->updated_at?->toIso8601String(),
            ],
            'receipt_settings' => $this->receiptSettings($settings, $tenant),
        ];
    }

    public function receiptSettings(?StoreSetting $settings, Tenant $tenant): array
    {
        return [
            'store_name' => $settings?->store_name ?: $tenant->name,
            'store_mode' => $settings?->store_mode ?: $tenant->store_mode,
            'store_address' => $settings?->store_address,
            'contact_number' => $settings?->contact_number,
            'receipt_header_note' => $settings?->receipt_header_note,
            'receipt_address' => $settings?->receipt_address,
            'receipt_contact' => $settings?->receipt_contact,
            'receipt_tin' => $settings?->receipt_tin,
            'receipt_footer' => $settings?->receipt_footer,
            'receipt_footer_note' => $settings?->receipt_footer_note
                ?: $settings?->receipt_footer
                ?: 'Thank you for supporting local!',
            'receipt_paper_width' => $settings?->receipt_paper_width ?: '58mm',
        ];
    }
}
