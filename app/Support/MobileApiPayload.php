<?php

namespace App\Support;

use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use App\Services\SaaS\PlanEntitlementService;
use App\Services\StoreAccessService;

class MobileApiPayload
{
    public function identity(
        User $user,
        Tenant $tenant,
        EntitlementService $entitlements,
        PlanEntitlementService $plans,
        StoreAccessService $storeAccess,
    ): array {
        $settings = StoreSetting::query()->first();
        $plan = $entitlements->planFor($tenant);
        $planEntitlements = $plans->plan($tenant);
        $tenantSubscription = $plans->subscription($tenant);
        $legacySubscription = $tenantSubscription ? null : $entitlements->subscriptionFor($tenant);
        $availableModules = $entitlements->availableModules($tenant);
        $configuredModules = $settings?->enabled_modules
            ?? StoreArchetypes::modulesForPreset($tenant->store_mode);

        return [
            'user' => $user->only(['id', 'name', 'email', 'role']),
            'permissions' => [
                'can_manage_catalog' => in_array($user->role, ['tenant_admin', 'manager'], true),
                'can_adjust_stock' => in_array($user->role, ['tenant_admin', 'manager'], true),
                'can_manage_staff' => $user->role === 'tenant_admin',
            ],
            'stores' => $this->authorizedStores($user, $storeAccess),
            'tenant' => [
                'id' => $tenant->id,
                'uuid' => $tenant->uuid,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'status' => $tenant->status,
                'store_archetype' => $tenant->store_mode,
            ],
            'entitlements' => [
                'plan' => [
                    ...$plan->only(['id', 'name', 'slug']),
                    'code' => $planEntitlements['code'],
                ],
                'features' => $planEntitlements['features'],
                'limits' => $planEntitlements['limits'],
                'available_modules' => $availableModules,
                'enabled_modules' => array_values(array_intersect($configuredModules, $availableModules)),
                'archetype_modules' => StoreArchetypes::modulesForPreset($tenant->store_mode),
            ],
            'subscription' => [
                'status' => $tenantSubscription?->status ?? $legacySubscription?->status,
                'cancel_at_period_end' => $tenantSubscription?->cancel_at_period_end
                    ?? $legacySubscription?->cancel_at_period_end,
                'trial_ends_at' => $tenantSubscription?->trial_ends_at?->toIso8601String()
                    ?? $legacySubscription?->trial_ends_at?->toIso8601String(),
                'current_period_end' => $tenantSubscription?->current_period_end?->toIso8601String()
                    ?? $legacySubscription?->current_period_end?->toIso8601String(),
                'grace_period_ends_at' => $tenantSubscription?->grace_period_ends_at?->toIso8601String()
                    ?? $legacySubscription?->grace_ends_at?->toIso8601String(),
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

    /**
     * @return list<array{store_uuid: string, name: string, tenant_uuid: string, tenant_name: string, is_child_workspace: bool}>
     */
    public function authorizedStores(User $user, StoreAccessService $storeAccess): array
    {
        return $storeAccess->storesFor($user, includeAccountWorkspaces: true)
            ->with('tenant:id,uuid,name,owner_tenant_id')
            ->orderBy('id')
            ->get()
            ->map(fn (Store $store): array => [
                'store_uuid' => $store->store_uuid,
                'name' => $store->name,
                'tenant_uuid' => $store->tenant->uuid,
                'tenant_name' => $store->tenant->name,
                'is_child_workspace' => $store->tenant->owner_tenant_id !== null,
            ])
            ->all();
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
