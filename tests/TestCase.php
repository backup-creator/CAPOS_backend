<?php

namespace Tests;

use App\Models\Tenant;
use App\Support\TenantContext;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('capos.legacy_pos_compatibility', true);

        if (app()->environment('testing') && Schema::hasTable('plans')) {
            $this->seed(DatabaseSeeder::class);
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
