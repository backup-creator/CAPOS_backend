<?php

it('allows Filament Alpine expressions under the production content security policy', function () {
    $this->app->detectEnvironment(static fn (): string => 'production');

    $response = $this->get('/admin/login');

    $response
        ->assertOk()
        ->assertHeader(
            'Content-Security-Policy',
            "default-src 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; font-src 'self' data:; connect-src 'self'",
        );
});

it('does not allow eval on non-Filament pages under the production content security policy', function () {
    $this->app->detectEnvironment(static fn (): string => 'production');

    $response = $this->get('/login');

    $response
        ->assertOk()
        ->assertHeader(
            'Content-Security-Policy',
            "default-src 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; font-src 'self' data:; connect-src 'self'",
        );
});
