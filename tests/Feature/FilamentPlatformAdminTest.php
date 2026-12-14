<?php

namespace Tests\Feature;

use App\Filament\Resources\Plans\Pages\ManagePlans;
use App\Filament\Resources\Subscriptions\Pages\ManageSubscriptions;
use App\Filament\Resources\Tenants\Pages\ManageTenants;
use App\Filament\Widgets\TenantsByPlanChart;
use App\Models\Plan;
use App\Models\Scopes\TenantScope;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use App\Support\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class FilamentPlatformAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('admin');
        app(TenantContext::class)->set(null);
    }

    public function test_demo_platform_admin_can_access_panel_and_platform_resources(): void
    {
        $admin = User::withoutGlobalScopes([TenantScope::class])
            ->where('email', 'platform.admin@posdemo.test')
            ->firstOrFail();

        $this->assertSame('platform_admin', $admin->role);
        $this->assertTrue($admin->canAccessPanel(Filament::getPanel('admin')));
        $this->get('/admin/login')->assertOk();

        $this->actingAs($admin)
            ->get('/admin')
            ->assertRedirect('/admin/dashboard');

        $this->get('/admin/dashboard')->assertOk();

        foreach (['tenants', 'plans', 'subscriptions', 'invoices', 'users', 'download-releases'] as $resource) {
            $this->get('/admin/'.$resource)->assertOk();
        }
    }

    public function test_platform_admin_login_redirects_to_the_filament_dashboard(): void
    {
        $this->withSession(['url.intended' => '/dashboard'])
            ->post('/login', [
                'email' => 'platform.admin@posdemo.test',
                'password' => 'DemoPass123!',
            ])->assertRedirect('/admin/dashboard');
    }

    public function test_tenants_by_plan_chart_renders_for_platform_admin(): void
    {
        $admin = User::withoutGlobalScopes([TenantScope::class])
            ->where('email', 'platform.admin@posdemo.test')
            ->firstOrFail();

        $this->actingAs($admin);

        Livewire::test(TenantsByPlanChart::class)
            ->assertOk()
            ->assertSee('Active tenants by plan');
    }

    public function test_tenant_admins_and_cashiers_are_forbidden_from_the_platform_panel(): void
    {
        foreach (['free.admin@posdemo.test', 'free.cashier@posdemo.test'] as $email) {
            $user = User::withoutGlobalScopes([TenantScope::class])->where('email', $email)->firstOrFail();

            $this->actingAs($user)->get('/admin')->assertForbidden();
            $this->actingAs($user)->get('/admin/download-releases')->assertForbidden();
        }
    }

    public function test_suspending_a_tenant_revokes_tokens_and_blocks_web_and_api_access(): void
    {
        $tenant = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
        $cashier = User::withoutGlobalScopes([TenantScope::class])
            ->where('email', 'free.cashier@posdemo.test')
            ->firstOrFail();
        $admin = User::withoutGlobalScopes([TenantScope::class])
            ->where('email', 'platform.admin@posdemo.test')
            ->firstOrFail();
        $token = $cashier->createToken('suspension-test')->plainTextToken;
        app(TenantContext::class)->set(null);
        $mobileToken = $this->postJson('/api/v1/mobile/auth/login', [
            'email' => $cashier->email,
            'password' => 'DemoPass123!',
            'device_name' => 'mobile-suspension-test',
        ])->assertOk()->json('token');

        $this->actingAs($admin);
        Livewire::test(ManageTenants::class)
            ->callTableAction('toggleStatus', $tenant);

        $this->assertDatabaseHas('tenants', ['id' => $tenant->id, 'status' => 'suspended']);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $cashier->id]);
        app(TenantContext::class)->set(null);
        $this->app['auth']->guard('web')->logout();
        $this->app['session']->flush();

        $this->post('/login', [
            'email' => $cashier->email,
            'password' => 'DemoPass123!',
        ])->assertSessionHasErrors('email');

        $this->withToken($token)->getJson('/api/sync/pull')->assertUnauthorized();
        $this->withToken($mobileToken)->getJson('/api/v1/mobile/bootstrap')->assertUnauthorized();
        $this->postJson('/api/auth/login', [
            'email' => $cashier->email,
            'password' => 'DemoPass123!',
        ])->assertUnprocessable();
        $this->postJson('/api/v1/mobile/auth/login', [
            'email' => $cashier->email,
            'password' => 'DemoPass123!',
            'device_name' => 'mobile-suspension-test',
        ])->assertUnprocessable();
    }

    public function test_legacy_platform_suspension_action_revokes_tenant_api_tokens(): void
    {
        $tenant = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
        $cashier = User::withoutGlobalScopes([TenantScope::class])
            ->where('email', 'free.cashier@posdemo.test')
            ->firstOrFail();
        $admin = User::withoutGlobalScopes([TenantScope::class])
            ->where('email', 'platform.admin@posdemo.test')
            ->firstOrFail();
        $token = $cashier->createToken('legacy-suspension-test')->plainTextToken;

        $this->actingAs($admin)
            ->post('/platform/tenants/'.$tenant->id.'/toggle-status')
            ->assertRedirect();

        $this->assertDatabaseHas('tenants', ['id' => $tenant->id, 'status' => 'suspended']);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $cashier->id]);
        $this->app['auth']->guard('web')->logout();
        $this->withToken($token)->getJson('/api/sync/pull')->assertUnauthorized();
    }

    public function test_simulated_payment_failure_grants_a_seven_day_grace_period_in_filament(): void
    {
        $subscription = Tenant::query()->where('slug', 'standard-demo')->firstOrFail()
            ->subscriptions()->firstOrFail();
        $admin = User::withoutGlobalScopes([TenantScope::class])
            ->where('email', 'platform.admin@posdemo.test')
            ->firstOrFail();

        $this->actingAs($admin);
        Livewire::test(ManageSubscriptions::class)
            ->callTableAction('simulatePaymentFailure', $subscription);

        $subscription->refresh();
        $this->assertSame('past_due', $subscription->status);
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $subscription->grace_ends_at->timestamp, 2);
    }

    public function test_plan_resource_changes_immediately_apply_to_entitlement_checks(): void
    {
        $plan = Plan::query()->where('slug', 'free')->firstOrFail();
        $tenant = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
        $admin = User::withoutGlobalScopes([TenantScope::class])
            ->where('email', 'platform.admin@posdemo.test')
            ->firstOrFail();

        $this->actingAs($admin);
        Livewire::test(ManagePlans::class)
            ->callTableAction('edit', $plan, ['max_records_per_month' => 1]);

        $this->assertSame(1, (int) $plan->fresh()->max_records_per_month);
        $this->expectException(ValidationException::class);
        app(EntitlementService::class)->assertMonthlySalesCapacity($tenant);
    }
}
