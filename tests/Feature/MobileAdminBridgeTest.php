<?php

namespace Tests\Feature;

use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PosPinService;
use App\Support\TenantContext;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MobileAdminBridgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_pin_creates_a_short_lived_bridge_and_opens_the_portal_in_a_web_session(): void
    {
        [$tenantId, $owner] = $this->standardOwner();
        $this->get('/login')->assertOk();
        $initialSessionId = session()->getId();
        $token = $this->mobileToken($owner);

        $response = $this->withToken($token)->postJson('/api/v1/mobile/admin-bridge-token', [
            'pin' => '123456',
        ])->assertOk()->assertJsonStructure(['bridge_url', 'expires_in'])
            ->assertJsonPath('expires_in', 60)
            ->assertJsonCount(2)
            ->assertHeaderContains('Cache-Control', 'no-store')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $bridgeUrl = $response->json('bridge_url');
        parse_str((string) parse_url($bridgeUrl, PHP_URL_QUERY), $query);
        $rawToken = $query['token'] ?? '';

        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $rawToken);
        $this->assertStringStartsWith(config('app.url').'/mobile-bridge/login?', $bridgeUrl);
        $this->assertTrue(app(CacheFactory::class)->store()->has('mobile-admin-bridge:'.hash('sha256', $rawToken)));
        $this->assertFalse(app(CacheFactory::class)->store()->has('mobile-admin-bridge:'.$rawToken));

        $this->withHeader('Authorization', '')->get($bridgeUrl)->assertRedirect('/dashboard')
            ->assertSessionHas('ca_pos_mobile_webview', true)
            ->assertHeaderContains('Cache-Control', 'no-store')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertAuthenticatedAs($owner, 'web');
        $this->assertNotSame($initialSessionId, session()->getId());
        $this->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('isMobileWebview', true)
            ->where('auth.user.id', $owner->id));

        $this->assertSame($tenantId, (int) $owner->fresh()->tenant_id);
    }

    public function test_manager_pin_can_open_an_allowlisted_portal_destination(): void
    {
        [$tenantId, $owner] = $this->standardOwner();
        app(TenantContext::class)->set($tenantId);
        $manager = User::create([
            'name' => 'Bridge Manager',
            'email' => 'bridge-manager@example.test',
            'password' => 'password',
            'role' => 'manager',
            'is_active' => true,
            ...app(PosPinService::class)->pinAttributesFor('4321'),
        ]);
        $manager->markEmailAsVerified();
        $store = Store::query()->where('tenant_id', $tenantId)->firstOrFail();
        $manager->stores()->attach($store->id, ['tenant_id' => $tenantId]);
        $token = $this->mobileToken($owner);

        $response = $this->withToken($token)->postJson('/api/v1/mobile/admin-bridge-token', [
            'pin' => '4321',
            'target' => '/reports',
        ])->assertOk();
        $bridgeUrl = $response->json('bridge_url');

        $this->withHeader('Authorization', '')->get($bridgeUrl)->assertRedirect('/eod-reports');
        $this->assertAuthenticatedAs($manager, 'web');
        $this->get('/eod-reports')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('pos/BusinessDayReports')
            ->where('isMobileWebview', true)
            ->where('auth.user.id', $manager->id));
    }

    public function test_bridge_tokens_are_single_use_and_replay_returns_an_expired_link_page(): void
    {
        [, $owner] = $this->standardOwner();
        $token = $this->mobileToken($owner);
        $bridgeUrl = $this->withToken($token)->postJson('/api/v1/mobile/admin-bridge-token', [
            'pin' => '123456',
            'target' => '/sales',
        ])->assertOk()->json('bridge_url');

        $this->withHeader('Authorization', '')->get($bridgeUrl)->assertRedirect('/sales');
        $this->get($bridgeUrl)->assertForbidden()->assertInertia(fn (Assert $page) => $page
            ->component('errors/Status')
            ->where('status', 403)
            ->where('title', 'Mobile admin link expired'));
    }

    public function test_expired_bridge_tokens_cannot_create_a_web_session(): void
    {
        [, $owner] = $this->standardOwner();
        $token = $this->mobileToken($owner);
        $bridgeUrl = $this->withToken($token)->postJson('/api/v1/mobile/admin-bridge-token', [
            'pin' => '123456',
        ])->assertOk()->json('bridge_url');
        $this->travel(61)->seconds();

        $this->withHeader('Authorization', '')->get($bridgeUrl)->assertForbidden()->assertInertia(fn (Assert $page) => $page
            ->component('errors/Status')
            ->where('status', 403)
            ->where('message', 'This link is invalid, expired, or already used. Request a new link from the CA-POS mobile app.'));
        $this->assertGuest('web');
    }

    public function test_cashier_pin_is_forbidden_from_issuing_an_admin_bridge(): void
    {
        [$tenantId] = $this->standardOwner();
        app(TenantContext::class)->set($tenantId);
        $cashier = User::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('role', 'tenant_user')
            ->firstOrFail();
        $token = $this->mobileToken($cashier);

        $this->withToken($token)->postJson('/api/v1/mobile/admin-bridge-token', [
            'pin' => '111111',
        ])->assertForbidden()
            ->assertJsonPath('message', 'A valid active Owner or Manager PIN is required.');
        $this->assertGuest('web');
    }

    public function test_bridge_token_endpoint_returns_401_without_a_sanctum_token(): void
    {
        $this->postJson('/api/v1/mobile/admin-bridge-token', [
            'pin' => '123456',
        ])->assertUnauthorized();
    }

    public function test_bridge_pin_matching_never_accepts_another_tenants_owner_or_manager_pin(): void
    {
        [$standardTenantId, $owner] = $this->standardOwner();
        $premiumTenantId = (int) Tenant::query()->where('slug', 'premium-demo')->value('id');
        app(TenantContext::class)->set($premiumTenantId);
        User::create([
            'name' => 'Other Tenant Manager',
            'email' => 'other-tenant-manager@example.test',
            'password' => 'password',
            'role' => 'manager',
            'is_active' => true,
            ...app(PosPinService::class)->pinAttributesFor('9876'),
        ]);
        app(TenantContext::class)->set($standardTenantId);
        $token = $this->mobileToken($owner);

        $this->withToken($token)->postJson('/api/v1/mobile/admin-bridge-token', [
            'pin' => '9876',
        ])->assertForbidden();
    }

    public function test_invalid_or_external_targets_fall_back_to_the_dashboard(): void
    {
        [, $owner] = $this->standardOwner();
        $token = $this->mobileToken($owner);
        $bridgeUrl = $this->withToken($token)->postJson('/api/v1/mobile/admin-bridge-token', [
            'pin' => '123456',
            'target' => 'https://attacker.example/steal',
        ])->assertOk()->json('bridge_url');

        $this->withHeader('Authorization', '')->get($bridgeUrl)->assertRedirect('/dashboard');
    }

    public function test_mobile_user_agent_sets_the_inertia_webview_prop_without_a_bridge_session(): void
    {
        [, $owner] = $this->standardOwner();

        $this->actingAs($owner, 'web')
            ->withHeader('User-Agent', 'Mozilla/5.0 CA-POS-Mobile/1.0')
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('isMobileWebview', true));
    }

    /**
     * @return array{int, User}
     */
    private function standardOwner(): array
    {
        $tenantId = (int) Tenant::query()->where('slug', 'standard-demo')->value('id');
        app(TenantContext::class)->set($tenantId);

        return [
            $tenantId,
            User::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('role', 'tenant_admin')->firstOrFail(),
        ];
    }

    private function mobileToken(User $user): string
    {
        app(TenantContext::class)->set(null);
        Auth::forgetGuards();

        return $this->postJson('/api/v1/mobile/auth/login', [
            'email' => $user->email,
            'password' => 'DemoPass123!',
            'device_name' => 'bridge-test-'.Str::random(8),
        ])->assertOk()->json('token');
    }
}
