<?php

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

test('registration screen can be rendered', function () {
    $response = $this->get('/register');

    $response->assertStatus(200);
});

test('public plan and registration data use the configured store archetypes', function () {
    $this->get('/')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Welcome')
            ->has('presets', 6)
            ->has('saasPlans', 3)
            ->where('saasPlans.0.code', 'starter_free')
            ->where('saasPlans.0.name', 'Cloud Starter Free')
            ->where('saasPlans.1.code', 'cloud_standard')
            ->where('saasPlans.2.code', 'cloud_premium')
            ->missing('plans'));

    $this->get('/register?plan_code=cloud_premium&business_type=service')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/Register')
            ->has('saasPlans', 3)
            ->has('presets', 6)
            ->where('selectedPlanCode', 'cloud_premium')
            ->where('selectedBusinessType', 'service'));

    $this->get('/register?plan=standalone_pro&business_type=service')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('selectedPlanCode', 'starter_free')
            ->where('selectedBusinessType', 'retail')
            ->missing('plans'));
});

test('new users can register', function () {
    Notification::fake();

    $response = $this->post('/register', [
        'organization_name' => 'Test Store',
        'store_name' => 'Test Store',
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'plan_code' => 'cloud_standard',
        'terms_accepted' => 'yes',
        'website' => '',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
    $this->assertDatabaseHas('tenants', ['name' => 'Test Store', 'status' => 'active']);
    $this->assertDatabaseHas('subscriptions', ['status' => 'trialing']);

    $user = User::withoutGlobalScopes()->where('email', 'test@example.com')->firstOrFail();
    expect($user->hasVerifiedEmail())->toBeFalse();
    Notification::assertSentTo($user, VerifyEmail::class);
});
