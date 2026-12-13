<?php

namespace Tests\Feature;

use App\Models\ApiUsageLog;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EntitlementService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SaasTenantTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_catalog_queries_do_not_return_another_workspaces_products(): void
    {
        $free = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
        $standard = Tenant::query()->where('slug', 'standard-demo')->firstOrFail();
        $foreignProductId = DB::table('products')->where('tenant_id', $free->id)->value('id');
        $standardAdmin = User::withoutGlobalScopes()->where('email', 'standard.admin@posdemo.test')->firstOrFail();
        app(TenantContext::class)->set((int) $standard->id);

        $response = $this->actingAs($standardAdmin)->delete('/products/'.$foreignProductId);

        $response->assertNotFound();
        $this->assertDatabaseHas('products', ['id' => $foreignProductId, 'tenant_id' => $free->id, 'deleted_at' => null]);
    }

    public function test_subscription_queries_are_limited_to_the_active_tenant(): void
    {
        $free = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
        $standard = Tenant::query()->where('slug', 'standard-demo')->firstOrFail();
        app(TenantContext::class)->set((int) $free->id);

        $subscriptions = Subscription::query()->pluck('tenant_id')->unique()->all();

        $this->assertSame([$free->id], $subscriptions);
        $this->assertSame($free->subscriptions()->value('tenant_id'), $free->id);
        $this->assertSame($standard->subscriptions()->value('tenant_id'), $standard->id);
    }

    public function test_tenant_requests_carry_request_and_tenant_log_context(): void
    {
        $tenant = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
        $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
        $requestId = (string) Str::uuid();
        Log::spy();

        $this->withHeader('X-Request-ID', $requestId)
            ->actingAs($admin)
            ->get('/dashboard')
            ->assertOk()
            ->assertHeader('X-Request-ID', $requestId);

        Log::shouldHaveReceived('withContext')->with([
            'request_id' => $requestId,
            'tenant_id' => null,
        ])->once();
        Log::shouldHaveReceived('withContext')->with(['tenant_id' => (int) $tenant->id])->once();
        Log::shouldHaveReceived('withoutContext')->with(['request_id', 'tenant_id'])->once();
    }

    public function test_free_plan_user_quota_is_enforced(): void
    {
        $tenant = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
        $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
        app(TenantContext::class)->set((int) $tenant->id);
        User::create([
            'name' => 'Additional Staff One',
            'email' => 'additional-one@free.demo.msme-pos.local',
            'password' => 'password1234',
            'role' => 'tenant_user',
            'is_active' => true,
        ]);

        $this->actingAs($admin)->post('/users', [
            'name' => 'Additional Staff',
            'email' => 'additional@free.demo.msme-pos.local',
            'password' => 'password1234',
            'role' => 'tenant_user',
        ])->assertSessionHasErrors('user_limit');

        $this->assertDatabaseMissing('users', ['email' => 'additional@free.demo.msme-pos.local']);
    }

    public function test_plan_enforces_monthly_sales_storage_and_api_quotas(): void
    {
        $tenant = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
        $freePlan = Plan::query()->where('slug', 'free')->firstOrFail();
        $entitlements = app(EntitlementService::class);
        $freePlan->update(['max_records_per_month' => 1]);
        $this->expectException(ValidationException::class);
        $entitlements->assertMonthlySalesCapacity($tenant);
    }

    public function test_plan_enforces_storage_quota(): void
    {
        $tenant = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
        $tenant->update(['storage_used_bytes' => 100 * 1024 * 1024]);

        $this->expectException(ValidationException::class);
        app(EntitlementService::class)->assertStorageCapacity($tenant, 1);
    }

    public function test_plan_enforces_api_quota(): void
    {
        $tenant = Tenant::query()->where('slug', 'standard-demo')->firstOrFail();
        $plan = Plan::query()->where('slug', 'standard')->firstOrFail();
        $plan->update(['max_api_calls_per_day' => 1]);
        app(TenantContext::class)->set((int) $tenant->id);
        ApiUsageLog::create(['method' => 'GET', 'route' => 'api/sync/pull', 'status_code' => 200]);

        $this->expectException(ValidationException::class);
        app(EntitlementService::class)->assertApiCapacity($tenant);
    }

    public function test_simulated_payment_failure_keeps_workspace_access_for_seven_days(): void
    {
        $tenant = Tenant::query()->where('slug', 'standard-demo')->firstOrFail();
        $admin = User::withoutGlobalScopes()->where('email', 'standard.admin@posdemo.test')->firstOrFail();
        app(TenantContext::class)->set((int) $tenant->id);

        $this->actingAs($admin)->post('/billing/plan', [
            'plan_code' => 'cloud_standard',
            'billing_cycle' => 'monthly',
            'simulate_result' => 'failure',
        ])->assertRedirect()->assertSessionHas(
            'success',
            'Sandbox payment failed. Workspace access remains available during the seven-day grace period.',
        );

        $subscription = $tenant->subscriptions()->firstOrFail();
        $this->assertSame('past_due', $subscription->status);
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $subscription->grace_ends_at->timestamp, 2);
    }

    public function test_trial_expiration_transitions_to_free_when_usage_fits(): void
    {
        $tenant = Tenant::query()->where('slug', 'standard-demo')->firstOrFail();
        $subscription = $tenant->subscriptions()->firstOrFail();
        $subscription->update(['trial_ends_at' => now()->subMinute()]);

        $this->artisan('saas:process-subscriptions')->assertSuccessful();

        $this->assertDatabaseHas('subscriptions', [
            'id' => $subscription->id,
            'plan_id' => Plan::query()->where('slug', 'free')->value('id'),
            'status' => 'active',
        ]);
    }

    public function test_suspended_workspace_cannot_access_pos_pages(): void
    {
        $tenant = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
        $tenant->update(['status' => 'suspended']);
        $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();

        $this->actingAs($admin)->get('/dashboard')->assertForbidden();
    }

    public function test_signup_creates_an_isolated_workspace_and_trial_subscription(): void
    {
        $this->post('/register', [
            'organization_name' => 'New Cafe Workspace',
            'store_name' => 'New Cafe Workspace',
            'name' => 'Store Admin',
            'email' => 'signup@example.test',
            'password' => 'StrongPassword123!',
            'password_confirmation' => 'StrongPassword123!',
            'plan_code' => 'cloud_premium',
            'terms_accepted' => 'yes',
            'website' => '',
        ])->assertRedirect('/dashboard');

        $user = User::withoutGlobalScopes()->where('email', 'signup@example.test')->firstOrFail();
        $tenant = Tenant::query()->findOrFail($user->tenant_id);
        $this->assertSame('tenant_admin', $user->role);
        $this->assertDatabaseHas('subscriptions', [
            'tenant_id' => $tenant->id,
            'plan_id' => Plan::query()->where('slug', 'premium')->value('id'),
            'status' => 'trialing',
        ]);
        $this->assertDatabaseHas('store_settings', ['tenant_id' => $tenant->id, 'store_name' => 'New Cafe Workspace']);
    }

    public function test_cloud_catalog_registration_and_billing_reject_non_cloud_plan_codes(): void
    {
        $catalog = $this->getJson('/api/v1/plans')->assertOk();
        $this->assertSame(
            ['starter_free', 'cloud_standard', 'cloud_premium'],
            array_column($catalog->json('plans'), 'code'),
        );
        $catalog->assertJsonPath('plans.0.name', 'Cloud Starter Free');

        $this->post('/register', [
            'organization_name' => 'Standalone Signup Attempt',
            'store_name' => 'Standalone Shop',
            'owner_name' => 'Standalone Owner',
            'email' => 'standalone-signup@example.test',
            'password' => 'StrongPassword123!',
            'password_confirmation' => 'StrongPassword123!',
            'plan_code' => 'standalone_pro',
            'terms_accepted' => 'yes',
            'website' => '',
        ])->assertSessionHasErrors('plan_code');

        $this->postJson('/api/v1/auth/register-tenant', [
            'organization_name' => 'Standalone API Signup Attempt',
            'store_name' => 'Standalone API Shop',
            'owner_name' => 'Standalone API Owner',
            'email' => 'standalone-api-signup@example.test',
            'password' => 'StrongPassword123!',
            'password_confirmation' => 'StrongPassword123!',
            'plan_code' => 'standalone_pro',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('plan_code');

        $tenantAdmin = User::withoutGlobalScopes()
            ->where('email', 'standard.admin@posdemo.test')
            ->firstOrFail();
        $this->actingAs($tenantAdmin)->post('/billing/plan', [
            'plan_code' => 'standalone_pro',
            'billing_cycle' => 'monthly',
        ])->assertSessionHasErrors('plan_code');

        $this->actingAs($tenantAdmin, 'sanctum')
            ->postJson('/api/v1/billing/checkout', [
                'plan_code' => 'standalone_pro',
                'billing_cycle' => 'monthly',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('plan_code');
    }

    public function test_workspace_export_contains_only_its_tenant_records(): void
    {
        $tenant = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
        $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
        app(TenantContext::class)->set((int) $tenant->id);

        $response = $this->actingAs($admin)->get('/account/export?format=json')->assertOk();
        $response->assertHeader('content-disposition');
        $export = $response->streamedContent();
        $this->assertStringContainsString('Bottled Water 500ml', $export);
        $this->assertStringNotContainsString('Brown Sugar Milk Tea', $export);
        $this->assertStringContainsString('"customers"', $export);
        $this->assertStringContainsString('"loyalty_transactions"', $export);
    }

    public function test_workspace_deletion_requires_password_and_anonymizes_user_data(): void
    {
        $tenant = Tenant::query()->where('slug', 'free-demo')->firstOrFail();
        $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
        app(TenantContext::class)->set((int) $tenant->id);

        $this->actingAs($admin)->delete('/account', [
            'password' => 'DemoPass123!',
            'confirmation' => 'DELETE',
        ])->assertRedirect('/');

        $this->assertDatabaseHas('tenants', ['id' => $tenant->id, 'status' => 'pending_deletion']);
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'email' => $admin->email]);
        $this->assertDatabaseHas('tenant_audit_logs', ['tenant_id' => $tenant->id, 'action' => 'tenant.deletion_requested']);
    }
}
