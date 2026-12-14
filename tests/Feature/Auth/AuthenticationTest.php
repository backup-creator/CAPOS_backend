<?php

use App\Models\TenantSubscription;
use App\Models\User;
use App\Support\TenantContext;
use Database\Seeders\DatabaseSeeder;

test('login screen can be rendered', function () {
    $response = $this->get('/login');

    $response->assertStatus(200);
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create(['role' => 'tenant_admin']);

    $response = $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('database seeder verifies platform and tenant demo accounts', function () {
    $emails = [
        'platform.admin@posdemo.test',
        'free.admin@posdemo.test',
        'free.cashier@posdemo.test',
        'standard.admin@posdemo.test',
        'standard.cashier@posdemo.test',
        'premium.admin@posdemo.test',
        'premium.cashier@posdemo.test',
    ];
    $users = User::withoutGlobalScopes()->whereIn('email', $emails)->get();

    expect($users)->toHaveCount(count($emails));

    foreach ($users as $user) {
        expect($user->hasVerifiedEmail())->toBeTrue();
    }
});

test('production login honors forwarded https and sends unverified tenant admins to email verification', function () {
    $this->seed(DatabaseSeeder::class);

    $registration = $this->postJson('/api/v1/auth/register-tenant', [
        'organization_name' => 'Proxy Login Business',
        'owner_name' => 'Proxy Login Admin',
        'email' => 'proxy-login-admin@example.test',
        'password' => 'StrongPassword123!',
        'password_confirmation' => 'StrongPassword123!',
    ])->assertCreated();

    $user = User::withoutGlobalScopes()->findOrFail($registration->json('user.id'));
    app(TenantContext::class)->set(null);
    $user->update(['email_verified_at' => null]);
    config(['app.env' => 'production']);

    $headers = [
        'X-Forwarded-Proto' => 'https',
        'X-Forwarded-Host' => 'candera.site',
        'X-Forwarded-Port' => '443',
    ];

    $this->withHeaders($headers)->get('/login')->assertOk();
    $this->withHeaders($headers)->post('/login', [
        'email' => $user->email,
        'password' => 'StrongPassword123!',
    ])->assertStatus(302)->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($user);
    $this->withHeaders($headers + ['Referer' => 'https://candera.site/login'])
        ->get('/dashboard')
        ->assertRedirect(route('verification.notice', absolute: false));
    $this->withHeaders($headers)->get('/verify-email')->assertOk();
});

test('tenant admins with unusable subscriptions are sent to billing instead of a redirect loop', function () {
    $this->seed(DatabaseSeeder::class);

    $registration = $this->postJson('/api/v1/auth/register-tenant', [
        'organization_name' => 'Paused Subscription Business',
        'owner_name' => 'Paused Subscription Admin',
        'email' => 'paused-subscription-admin@example.test',
        'password' => 'StrongPassword123!',
        'password_confirmation' => 'StrongPassword123!',
    ])->assertCreated();

    $user = User::withoutGlobalScopes()->findOrFail($registration->json('user.id'));
    app(TenantContext::class)->set(null);
    $user->markEmailAsVerified();
    TenantSubscription::query()->where('tenant_id', $user->tenant_id)->update(['status' => 'canceled']);
    config(['app.env' => 'production']);

    $headers = [
        'X-Forwarded-Proto' => 'https',
        'X-Forwarded-Host' => 'candera.site',
        'X-Forwarded-Port' => '443',
    ];

    $this->withHeaders($headers)->post('/login', [
        'email' => $user->email,
        'password' => 'StrongPassword123!',
    ])->assertStatus(302)->assertRedirect(route('dashboard', absolute: false));

    $this->withHeaders($headers + ['Referer' => 'https://candera.site/login'])
        ->get('/dashboard')
        ->assertStatus(302)
        ->assertRedirect(route('billing', absolute: false));
    $this->withHeaders($headers)->get('/billing')->assertOk();
});

test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create();

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
});

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post('/logout');

    $this->assertGuest();
    $response->assertRedirect('/');
});

test('users can logout when the database cache lock table is configured', function () {
    config(['cache.default' => 'database']);

    $user = User::factory()->create();

    $response = $this->actingAs($user)->post('/logout');

    $this->assertGuest();
    $response->assertRedirect('/');
});
