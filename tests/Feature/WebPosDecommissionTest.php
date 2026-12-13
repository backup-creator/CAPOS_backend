<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebPosDecommissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_pos_routes_redirect_or_return_410_without_rendering_register(): void
    {
        config()->set('capos.legacy_pos_compatibility', false);
        $admin = User::withoutGlobalScopes()
            ->where('email', 'free.admin@posdemo.test')
            ->firstOrFail();

        $this->actingAs($admin)->get('/pos')->assertRedirect('/dashboard');
        $this->actingAs($admin)->get('/pos/terminal')->assertRedirect('/dashboard');
        $this->actingAs($admin)->postJson('/pos/terminal/sync/push', [])
            ->assertGone()
            ->assertJsonPath('code', 'LEGACY_WEB_POS_DECOMMISSIONED');
        $token = $admin->createToken('stage4')->plainTextToken;
        $this->withToken($token)->postJson('/api/sync/push', [])
            ->assertGone()
            ->assertJsonPath('code', 'LEGACY_WEB_POS_DECOMMISSIONED');
    }

    public function test_terminal_page_renders_when_legacy_compatibility_is_enabled(): void
    {
        config()->set('capos.legacy_pos_compatibility', true);
        $admin = User::withoutGlobalScopes()
            ->where('email', 'free.admin@posdemo.test')
            ->firstOrFail();

        $this->actingAs($admin)->get('/pos/terminal')->assertOk()->assertInertia(
            fn ($page) => $page->component('pos/Terminal'),
        );
    }

    public function test_mobile_routes_and_allowlisted_admin_routes_remain_available(): void
    {
        $admin = User::withoutGlobalScopes()
            ->where('email', 'free.admin@posdemo.test')
            ->firstOrFail();
        $token = $this->postJson('/api/v1/mobile/auth/login', [
            'email' => $admin->email,
            'password' => 'DemoPass123!',
            'device_name' => 'stage4-test',
        ]);
        $token->assertOk();

        foreach (['/dashboard', '/products', '/inventory', '/sales', '/reports', '/settings', '/eod-reports', '/store-settings'] as $route) {
            $response = $this->actingAs($admin)->get($route);
            if ($route === '/settings') {
                $response->assertRedirect();
            } else {
                $response->assertSuccessful();
            }
        }
    }

    public function test_stage45_cloud_hq_pages_render_and_licensing_is_authorized(): void
    {
        $admin = User::withoutGlobalScopes()
            ->where('email', 'free.admin@posdemo.test')
            ->firstOrFail();
        $platformAdmin = User::withoutGlobalScopes()
            ->where('email', 'platform.admin@posdemo.test')
            ->firstOrFail();

        $this->actingAs($admin)->get('/reports')->assertSuccessful();
        $this->actingAs($admin)->get('/platform/licensing')->assertForbidden();
        $this->actingAs($platformAdmin)->get('/platform/licensing')->assertSuccessful();

        $this->actingAs($admin)->get('/inventory')->assertSuccessful();
        $this->actingAs($admin)->get('/sales')->assertSuccessful();
        $this->actingAs($platformAdmin)->get('/platform/licensing')->assertInertia(
            fn ($page) => $page->component('cloud-hq/Licensing'),
        );
    }
}
