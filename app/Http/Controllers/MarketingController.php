<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use App\Support\StoreArchetypes;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

class MarketingController extends Controller
{
    public function home(): Response
    {
        $plans = Plan::query()->where('is_active', true)->orderBy('monthly_price')->get();
        $plans->each(fn (Plan $plan) => $plan->setAttribute(
            'available_modules',
            StoreArchetypes::availableModulesForPlan($plan),
        ));

        return Inertia::render('Welcome', [
            'plans' => $plans,
            'saasPlans' => $this->configuredPlans(),
            'presets' => StoreArchetypes::presets(),
        ]);
    }

    public function terms(): Response
    {
        return Inertia::render('legal/Terms', [
            'plans' => $this->configuredPlans(),
        ]);
    }

    public function privacy(): Response
    {
        return Inertia::render('legal/Privacy');
    }

    public function robots(): HttpResponse
    {
        $baseUrl = rtrim(config('app.url'), '/');

        return response(
            "User-agent: *\nAllow: /\nDisallow: /admin\nDisallow: /admin/\nDisallow: /dashboard\nDisallow: /platform\nDisallow: /api/\nDisallow: /account/\nSitemap: {$baseUrl}/sitemap.xml\n",
            200,
            ['Content-Type' => 'text/plain; charset=utf-8'],
        );
    }

    public function sitemap(): HttpResponse
    {
        $baseUrl = rtrim(config('app.url'), '/');
        $urls = ['/', '/legal/terms', '/legal/privacy'];
        $items = collect($urls)->map(fn (string $path): string => '<url><loc>'.e($baseUrl.$path).'</loc></url>')->implode('');

        return response(
            '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.$items.'</urlset>',
            200,
            ['Content-Type' => 'application/xml; charset=utf-8'],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function configuredPlans(): array
    {
        return collect(config('capos_plans', []))
            ->map(fn (array $plan, string $code): array => ['code' => $code, ...$plan])
            ->values()
            ->all();
    }
}
