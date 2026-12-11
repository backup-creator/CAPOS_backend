<?php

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
            ->where('plans.0.available_modules', ['retail', 'cafe'])
            ->where('plans.1.available_modules', ['retail', 'cafe', 'restaurant', 'weight_bulk', 'loyalty']));

    $this->get('/register?plan=premium&business_type=service')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/Register')
            ->where('selectedPlan', 'premium')
            ->where('selectedBusinessType', 'service'));

    $this->get('/register?plan=free&business_type=service')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('selectedPlan', 'free')
            ->where('selectedBusinessType', 'retail'));
});

test('new users can register', function () {
    $response = $this->post('/register', [
        'store_name' => 'Test Store',
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'plan' => 'standard',
        'terms_accepted' => 'yes',
        'website' => '',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
    $this->assertDatabaseHas('tenants', ['name' => 'Test Store', 'status' => 'active']);
    $this->assertDatabaseHas('subscriptions', ['status' => 'trialing']);
});
