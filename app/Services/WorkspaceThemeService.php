<?php

namespace App\Services;

use App\Models\StoreSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\SaaS\PlanEntitlementService;
use App\Support\TenantContext;

class WorkspaceThemeService
{
    /**
     * @var list<array{key: string, label: string, premium: bool}>
     */
    private const THEMES = [
        ['key' => 'default', 'label' => 'Default / Store Brand', 'premium' => false],
        ['key' => 'cafe', 'label' => 'Café Coffee & Cream', 'premium' => true],
        ['key' => 'fast-food', 'label' => 'Fast Food Red & Yellow', 'premium' => true],
        ['key' => 'fresh', 'label' => 'Fresh Green', 'premium' => true],
        ['key' => 'orange', 'label' => 'Modern Orange', 'premium' => true],
    ];

    public function __construct(
        private readonly TenantWorkspaceService $workspaces,
        private readonly PlanEntitlementService $entitlements,
        private readonly TenantContext $tenantContext,
        private readonly TenantProvisioner $provisioner,
    ) {}

    /**
     * @return list<array{key: string, label: string, premium: bool}>
     */
    public function options(): array
    {
        return self::THEMES;
    }

    /**
     * @return list<string>
     */
    public function themeKeys(): array
    {
        return array_column(self::THEMES, 'key');
    }

    public function selectedWorkspace(User $user, ?string $workspaceUuid): ?Tenant
    {
        if (! $user->tenant_id) {
            return null;
        }

        if ($user->role === 'tenant_admin' && $workspaceUuid !== null && $workspaceUuid !== '') {
            if (Tenant::query()->where('uuid', $workspaceUuid)->exists()) {
                return $this->workspaces->resolve($user, $workspaceUuid);
            }
        }

        return Tenant::withTrashed()->find($user->tenant_id);
    }

    public function themeFor(Tenant $workspace): string
    {
        $theme = $this->tenantContext->run(
            (int) $workspace->id,
            fn (): ?string => StoreSetting::query()->latest('id')->value('theme_key'),
        );

        if (! is_string($theme) || ! in_array($theme, $this->themeKeys(), true)) {
            return 'default';
        }

        if ($theme !== 'default' && ! $this->canUsePremiumThemes($workspace)) {
            return 'default';
        }

        return $theme;
    }

    public function canUsePremiumThemes(Tenant $workspace): bool
    {
        return $this->premiumThemesViolation($workspace) === null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function premiumThemesViolation(Tenant $workspace): ?array
    {
        if (! config('capos.enforce_saas_entitlements', true)) {
            return null;
        }

        return $this->entitlements->featureViolation($workspace, 'premium_themes');
    }

    public function updateTheme(Tenant $workspace, string $themeKey): void
    {
        $this->tenantContext->run((int) $workspace->id, function () use ($workspace, $themeKey): void {
            $settings = $this->provisioner->ensureStoreSettings($workspace);
            $settings->update(['theme_key' => $themeKey]);
        });
    }
}
