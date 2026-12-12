<?php

use App\Models\Category;
use App\Models\User;
use App\Support\TenantContext;
use Inertia\Testing\AssertableInertia as Assert;

test('visiting the categories path redirects to the products catalog', function () {
    $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    app(TenantContext::class)->set((int) $admin->tenant_id);

    $this->actingAs($admin)->get('/categories')->assertRedirect('/products');
});

test('admins can create and edit category colors', function () {
    $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    app(TenantContext::class)->set((int) $admin->tenant_id);

    $this->actingAs($admin)->from('/products')->post('/categories', [
        'name' => 'Color Test Drinks',
        'slug' => 'color-test-drinks',
        'sort_order' => 0,
        'is_active' => true,
        'color' => '#2563eb',
    ])->assertRedirect('/products');

    $category = Category::query()->where('slug', 'color-test-drinks')->firstOrFail();
    expect($category->color)->toBe('#2563eb');

    $this->actingAs($admin)->from('/products')->put("/categories/{$category->id}", [
        'name' => $category->name,
        'slug' => $category->slug,
        'sort_order' => $category->sort_order,
        'is_active' => $category->is_active,
        'color' => '#f97316',
    ])->assertRedirect('/products');

    expect($category->fresh()->color)->toBe('#f97316');
});

test('new categories use the default color when no color is submitted', function () {
    $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    app(TenantContext::class)->set((int) $admin->tenant_id);

    $this->actingAs($admin)->from('/products')->post('/categories', [
        'name' => 'Fallback Color Drinks',
        'slug' => 'fallback-color-drinks',
        'sort_order' => 0,
        'is_active' => true,
    ])->assertRedirect('/products');

    $category = Category::query()->where('slug', 'fallback-color-drinks')->firstOrFail();
    expect($category->color)->toBe('#64748b');
});

test('the web POS receives saved category colors', function () {
    $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    app(TenantContext::class)->set((int) $admin->tenant_id);
    $category = Category::create([
        'name' => 'Visible Category Color',
        'slug' => 'visible-category-color',
        'color' => '#16a34a',
        'is_active' => true,
    ]);

    $this->actingAs($admin)->get('/pos/terminal')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('pos/Terminal')
            ->where('categories', fn ($categories) => $categories->contains(
                fn (array $item): bool => $item['id'] === $category->id && $item['color'] === '#16a34a',
            )));
});

test('category colors must be six-digit hexadecimal values', function () {
    $admin = User::withoutGlobalScopes()->where('email', 'free.admin@posdemo.test')->firstOrFail();
    app(TenantContext::class)->set((int) $admin->tenant_id);

    $this->actingAs($admin)->from('/products')->post('/categories', [
        'name' => 'Invalid Color Drinks',
        'slug' => 'invalid-color-drinks',
        'sort_order' => 0,
        'is_active' => true,
        'color' => 'red; background:url(javascript:alert(1))',
    ])->assertRedirect('/products')
        ->assertSessionHasErrors('color');

    $this->assertDatabaseMissing('categories', ['slug' => 'invalid-color-drinks']);
});
