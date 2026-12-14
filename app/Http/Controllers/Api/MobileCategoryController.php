<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MobileCategoryController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $this->authorizeCatalogManagement($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'color' => ['sometimes', 'required', 'string', 'regex:/\A#[0-9A-Fa-f]{6}\z/'],
        ]);
        $slug = Str::slug(($data['slug'] ?? null) ?: $data['name']);

        $this->assertSlugAvailable($slug);

        $category = Category::query()->create([
            'name' => $data['name'],
            'slug' => $slug,
            'sort_order' => $data['sort_order'] ?? 0,
            'is_active' => $data['is_active'] ?? true,
            'color' => $data['color'] ?? Category::DEFAULT_COLOR,
        ]);

        return response()->json(['category' => $this->categoryPayload($category)], 201);
    }

    public function update(Request $request, int $category): JsonResponse
    {
        $this->authorizeCatalogManagement($request);
        $category = Category::query()->findOrFail($category);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'color' => ['sometimes', 'required', 'string', 'regex:/\A#[0-9A-Fa-f]{6}\z/'],
        ]);

        if (array_key_exists('name', $data) || array_key_exists('slug', $data)) {
            $slug = Str::slug(($data['slug'] ?? null) ?: ($data['name'] ?? $category->name));
            $this->assertSlugAvailable($slug, (int) $category->id);
            $data['slug'] = $slug;
        }

        $category->update($data);

        return response()->json(['category' => $this->categoryPayload($category->refresh())]);
    }

    public function destroy(Request $request, int $category): JsonResponse
    {
        $this->authorizeCatalogManagement($request);
        $category = Category::query()->findOrFail($category);
        $category->delete();

        return response()->json(['message' => 'Category archived.']);
    }

    private function authorizeCatalogManagement(Request $request): void
    {
        abort_unless(in_array($request->user()->role, ['tenant_admin', 'manager'], true), 403);
    }

    private function assertSlugAvailable(string $slug, ?int $exceptId = null): void
    {
        $categoryQuery = Category::withTrashed()->where('slug', $slug);
        if ($exceptId !== null) {
            $categoryQuery->whereKeyNot($exceptId);
        }

        if ($categoryQuery->exists()) {
            throw ValidationException::withMessages([
                'slug' => ['This category slug is already in use.'],
            ]);
        }
    }

    /**
     * @return array{id: int, name: string, slug: string, sort_order: int, is_active: bool, color: string}
     */
    private function categoryPayload(Category $category): array
    {
        return $category->only(['id', 'name', 'slug', 'sort_order', 'is_active', 'color']);
    }
}
