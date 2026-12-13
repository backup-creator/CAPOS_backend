<?php

use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\TenantWorkspaceService;
use Inertia\Testing\AssertableInertia as Assert;

test('premium business templates persist on the selected workspace only', function () {
    $owner = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
    $root = Tenant::query()->findOrFail($owner->homeTenantId());
    TenantSubscription::query()->where('tenant_id', $root->id)->update(['plan_code' => 'cloud_premium']);
    $workspace = app(TenantWorkspaceService::class)->create($owner, 'Theme Test Business', 'cafe');

    $this->actingAs($owner)
        ->withSession(['active_workspace_uuid' => $workspace->uuid])
        ->patch('/settings/appearance/theme', ['theme_key' => 'cafe'])
        ->assertRedirect('/settings/appearance')
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('store_settings', [
        'tenant_id' => $workspace->id,
        'theme_key' => 'cafe',
    ]);
    $this->assertDatabaseHas('store_settings', [
        'tenant_id' => $root->id,
        'theme_key' => 'default',
    ]);

    $this->get('/settings/appearance')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('settings/Appearance')
        ->where('workspaceName', 'Theme Test Business')
        ->where('workspaceTheme', 'cafe')
        ->where('canUsePremiumThemes', true));
});

test('free and standard accounts cannot save premium templates', function (string $email, string $planCode) {
    $admin = User::withoutGlobalScopes()->where('email', $email)->firstOrFail();
    $tenant = Tenant::query()->findOrFail($admin->homeTenantId());
    TenantSubscription::query()->where('tenant_id', $tenant->id)->update(['plan_code' => $planCode]);

    $this->actingAs($admin)
        ->patch('/settings/appearance/theme', ['theme_key' => 'orange'])
        ->assertRedirect('/settings/appearance')
        ->assertSessionHasErrors([
            'theme_key' => 'Premium templates require a Cloud Premium plan.',
        ])
        ->assertSessionHas('upgrade_prompt');

    $this->assertDatabaseHas('store_settings', [
        'tenant_id' => $tenant->id,
        'theme_key' => 'default',
    ]);
})->with([
    'starter free' => ['free.admin@posdemo.test', 'starter_free'],
    'cloud standard' => ['standard.admin@posdemo.test', 'cloud_standard'],
]);

test('default template remains available on the free plan', function () {
    $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    $tenant = Tenant::query()->findOrFail($admin->homeTenantId());

    $this->actingAs($admin)
        ->patch('/settings/appearance/theme', ['theme_key' => 'default'])
        ->assertRedirect('/settings/appearance')
        ->assertSessionHasNoErrors();

    $this->from('/settings/appearance')->patch('/settings/appearance/theme', ['theme_key' => 'dark'])
        ->assertRedirect('/settings/appearance')
        ->assertSessionHasErrors('theme_key');

    $this->assertDatabaseHas('store_settings', [
        'tenant_id' => $tenant->id,
        'theme_key' => 'default',
    ]);
});

test('a saved premium template is not applied after downgrading from premium', function () {
    $admin = User::withoutGlobalScopes()->where('email', 'premium.admin@posdemo.test')->firstOrFail();
    $tenant = Tenant::query()->findOrFail($admin->homeTenantId());
    $subscription = TenantSubscription::query()->where('tenant_id', $tenant->id)->firstOrFail();
    $subscription->update(['plan_code' => 'cloud_premium']);

    $this->actingAs($admin)
        ->patch('/settings/appearance/theme', ['theme_key' => 'cafe'])
        ->assertRedirect('/settings/appearance')
        ->assertSessionHasNoErrors();

    $subscription->update(['plan_code' => 'cloud_standard']);

    $this->get('/settings/appearance')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('workspaceTheme', 'default')
        ->where('canUsePremiumThemes', false));
    $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('workspaceTheme', 'default'));

    $this->assertDatabaseHas('store_settings', [
        'tenant_id' => $tenant->id,
        'theme_key' => 'cafe',
    ]);
});

test('theme updates require a tenant admin and cannot target another account workspace', function () {
    $cashier = User::withoutGlobalScopes()->where('email', 'free.cashier@posdemo.test')->firstOrFail();
    $foreignWorkspace = Tenant::query()->where('slug', 'premium-demo')->firstOrFail();

    $this->actingAs($cashier)
        ->patch('/settings/appearance/theme', ['theme_key' => 'default'])
        ->assertForbidden();

    $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    $this->actingAs($admin)
        ->withSession(['active_workspace_uuid' => $foreignWorkspace->uuid])
        ->patch('/settings/appearance/theme', ['theme_key' => 'cafe'])
        ->assertNotFound();

    $this->assertDatabaseHas('store_settings', [
        'tenant_id' => $foreignWorkspace->id,
        'theme_key' => 'default',
    ]);
});

test('platform administrators can still open personal appearance settings', function () {
    $platformAdmin = User::factory()->create([
        'tenant_id' => null,
        'role' => 'platform_admin',
    ]);

    $this->actingAs($platformAdmin)->get('/settings/appearance')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('settings/Appearance')
        ->where('workspaceTheme', 'default')
        ->where('canManageWorkspaceTheme', false));
});
