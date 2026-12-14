<?php

use App\Models\BillingInvoice;
use App\Models\BillingPayment;
use App\Models\Product;
use App\Models\Store;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Support\TenantContext;
use Database\Seeders\Mcs534DemoSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

it('serves both health endpoints with database and sodium checks and request ids', function () {
    foreach (['/health', '/api/health'] as $path) {
        $response = $this->getJson($path);

        $response->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.app', 'ok')
            ->assertJsonPath('checks.database', 'ok')
            ->assertJsonPath('checks.sodium', 'ok')
            ->assertJsonStructure(['timestamp'])
            ->assertHeader('X-Request-Id');

        expect(Str::isUuid($response->headers->get('X-Request-Id')))->toBeTrue();
    }

    $this->getJson('/missing-health-route')
        ->assertNotFound()
        ->assertHeader('X-Request-Id');
});

it('preserves valid request ids, generates missing ids, and enriches tenant log context', function () {
    $tenantAdmin = User::withoutGlobalScopes()
        ->where('email', 'standard.admin@posdemo.test')
        ->firstOrFail();
    $requestId = (string) Str::uuid();
    Log::spy();

    $response = $this->actingAs($tenantAdmin, 'sanctum')
        ->withHeader('X-Request-Id', $requestId)
        ->getJson('/api/v1/tenant/usage');

    $response->assertOk()->assertHeader('X-Request-Id', $requestId);
    Log::shouldHaveReceived('withContext')
        ->with(Mockery::on(fn (array $context): bool => ($context['request_id'] ?? null) === $requestId
            && (int) ($context['tenant_id'] ?? 0) === (int) $tenantAdmin->tenant_id
            && (int) ($context['user_id'] ?? 0) === (int) $tenantAdmin->id
            && ($context['method'] ?? null) === 'GET'))
        ->atLeast()
        ->once();

    $generatedResponse = $this->actingAs($tenantAdmin, 'sanctum')->getJson('/api/v1/tenant/usage');

    $generatedResponse->assertOk();
    expect(Str::isUuid($generatedResponse->headers->get('X-Request-Id')))->toBeTrue();
});

it('throttles repeated failed login attempts by ip and email', function () {
    $email = Str::uuid().'@example.test';

    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->postJson('/login', [
            'email' => $email,
            'password' => 'invalid-password',
        ])->assertUnprocessable();
    }

    $this->postJson('/login', [
        'email' => $email,
        'password' => 'invalid-password',
    ])->assertTooManyRequests();
});

it('seeds synthetic demo tenants idempotently with configured plans and starter sku limit', function () {
    $this->seed(Mcs534DemoSeeder::class);
    $countsAfterFirstRun = [
        'tenants' => Tenant::query()->whereIn('slug', [
            'mcs534-kape-iloilo-starter',
            'mcs534-batchoy-house-standard',
            'mcs534-western-visayas-mart-premium',
        ])->count(),
        'users' => User::withoutGlobalScopes()->whereIn('email', [
            'platform.admin@capos.example.test',
            'starter.admin@capos.example.test',
            'starter.staff@capos.example.test',
            'standard.admin@capos.example.test',
            'standard.staff@capos.example.test',
            'premium.admin@capos.example.test',
            'premium.staff@capos.example.test',
        ])->count(),
    ];

    $this->seed(Mcs534DemoSeeder::class);

    $starter = Tenant::query()->where('slug', 'mcs534-kape-iloilo-starter')->firstOrFail();
    $standard = Tenant::query()->where('slug', 'mcs534-batchoy-house-standard')->firstOrFail();
    $premium = Tenant::query()->where('slug', 'mcs534-western-visayas-mart-premium')->firstOrFail();
    $starterSubscription = TenantSubscription::query()->where('tenant_id', $starter->id)->firstOrFail();

    $seededUsers = User::withoutGlobalScopes()->whereIn('email', [
        'platform.admin@capos.example.test',
        'starter.admin@capos.example.test',
        'starter.staff@capos.example.test',
        'standard.admin@capos.example.test',
        'standard.staff@capos.example.test',
        'premium.admin@capos.example.test',
        'premium.staff@capos.example.test',
    ])->get();

    expect($countsAfterFirstRun)
        ->toBe(['tenants' => 3, 'users' => 7])
        ->and($seededUsers)->toHaveCount(7);
    foreach ($seededUsers as $user) {
        expect($user->hasVerifiedEmail())->toBeTrue();
    }

    $platformAdmin = $seededUsers->firstWhere('email', 'platform.admin@capos.example.test');
    app(TenantContext::class)->set(null);
    $demoPassword = config('app.demo_seed_password') ?: 'CaposDemo!2026';
    expect(Hash::check(
        $demoPassword,
        $platformAdmin->password,
    ))->toBeTrue();

    $this->post('/login', [
        'email' => $platformAdmin->email,
        'password' => $demoPassword,
    ])->assertRedirect('/admin/dashboard');
    $this->get('/admin/dashboard')->assertOk();

    expect(Tenant::query()->whereIn('slug', [
        'mcs534-kape-iloilo-starter',
        'mcs534-batchoy-house-standard',
        'mcs534-western-visayas-mart-premium',
    ])->count())
        ->toBe(3)
        ->and(User::withoutGlobalScopes()->whereIn('email', [
            'platform.admin@capos.example.test',
            'starter.admin@capos.example.test',
            'starter.staff@capos.example.test',
            'standard.admin@capos.example.test',
            'standard.staff@capos.example.test',
            'premium.admin@capos.example.test',
            'premium.staff@capos.example.test',
        ])->count())
        ->toBe(7)
        ->and($starterSubscription->plan_code)
        ->toBe('starter_free')
        ->and($starterSubscription->status)
        ->toBe('active');
});

it('seeds presentation tenants in production without creating another platform admin', function () {
    $this->app->instance('env', 'production');
    config(['app.demo_seed_password' => 'PresentationOnly!2026Secure']);

    app(Mcs534DemoSeeder::class)->run();

    $demoUsers = User::withoutGlobalScopes()
        ->whereIn('email', [
            'starter.admin@capos.example.test',
            'starter.staff@capos.example.test',
            'standard.admin@capos.example.test',
            'standard.staff@capos.example.test',
            'premium.admin@capos.example.test',
            'premium.staff@capos.example.test',
        ])
        ->get();

    expect($demoUsers)->toHaveCount(6)
        ->and(User::withoutGlobalScopes()->where('email', 'platform.admin@capos.example.test')->exists())->toBeFalse();

    foreach ($demoUsers as $demoUser) {
        expect($demoUser->hasVerifiedEmail())->toBeTrue()
            ->and(Hash::check('PresentationOnly!2026Secure', $demoUser->password))->toBeTrue();
    }
});

it('requires a long demo password before seeding presentation tenants in production', function () {
    $this->app->instance('env', 'production');
    config(['app.demo_seed_password' => 'short']);
    $this->expectException(RuntimeException::class);
    $this->expectExceptionMessage('Set DEMO_SEED_PASSWORD');

    app(Mcs534DemoSeeder::class)->run();

    expect(Product::withoutGlobalScopes()->where('tenant_id', $starter->id)->where('is_active', true)->count())->toBe(14)
        ->and(Store::query()->where('tenant_id', $starter->id)->count())->toBe(1)
        ->and(Store::query()->where('tenant_id', $standard->id)->count())->toBe(1)
        ->and(Store::query()->where('tenant_id', $premium->id)->count())->toBe(2)
        ->and(TenantSubscription::query()->where('tenant_id', $standard->id)->value('plan_code'))->toBe('cloud_standard')
        ->and(TenantSubscription::query()->where('tenant_id', $premium->id)->value('plan_code'))->toBe('cloud_premium');

    expect(SubscriptionPlan::query()->whereIn('code', [
        'starter_free',
        'cloud_standard',
        'cloud_premium',
    ])->count())->toBe(3);

    foreach ([$standard, $premium] as $tenant) {
        $invoice = BillingInvoice::query()->where('tenant_id', $tenant->id)->firstOrFail();
        expect($invoice->status)->toBe('paid')
            ->and(BillingPayment::query()->where('invoice_id', $invoice->id)->where('status', 'succeeded')->exists())
            ->toBeTrue();
    }
});
