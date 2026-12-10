<?php

namespace Tests;

use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (app()->environment('testing') && Schema::hasTable('plans')) {
            $this->seed(\Database\Seeders\DatabaseSeeder::class);
            app(TenantContext::class)->set(
                (int) Tenant::query()->where('slug', 'free-demo')->value('id'),
            );
        }
    }

    protected function tearDown(): void
    {
        if (app()->bound(TenantContext::class)) {
            app(TenantContext::class)->set(null);
        }

        parent::tearDown();
    }
}
