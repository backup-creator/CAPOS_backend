<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Services\SaaS\PlanEntitlementService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class EnforcePlanEntitlement
{
    public function handle(
        Request $request,
        Closure $next,
        ?string $entitlement = null,
        ?string $limitKey = null,
    ): Response {
        if (! config('capos.enforce_saas_entitlements', true)) {
            return $next($request);
        }

        $tenantId = $request->user()?->tenant_id;
        if (! $tenantId) {
            return $next($request);
        }

        $tenant = Tenant::query()->findOrFail($tenantId);
        $service = app(PlanEntitlementService::class);
        $isApiRequest = $entitlement === 'api_calls_per_day' || $request->is('api/*');
        $currentUsage = $isApiRequest
            ? $service->incrementApiUsage($tenant)
            : $service->usage($tenant)['api_calls_today'];
        $plan = $service->plan($tenant);
        $features = $plan['features'] ?? [];
        $limits = $plan['limits'] ?? [];

        if ($entitlement !== null && array_key_exists($entitlement, $features)) {
            $violation = $service->featureViolation($tenant, $entitlement);
            if ($violation !== null) {
                return response()->json($violation, 403);
            }
        } elseif ($entitlement !== null && array_key_exists($entitlement, $limits)) {
            $limitKey = $entitlement;
        }

        $apiLimit = $limits['api_calls_per_day'] ?? null;
        if ($isApiRequest && $apiLimit !== null && $currentUsage > $apiLimit) {
            return response()->json($service->upgradeEnvelope(
                $tenant,
                'PLAN_LIMIT_EXCEEDED',
                'api_calls_per_day',
                $currentUsage,
                $apiLimit,
            ), 402);
        }

        if ($limitKey !== null && $limitKey !== 'api_calls_per_day') {
            $violation = $service->limitViolation($tenant, $limitKey);
            if ($violation !== null) {
                $field = match ($limitKey) {
                    'max_users' => 'user_limit',
                    'max_skus' => 'sku_limit',
                    default => $limitKey,
                };

                if ($request->header('X-Inertia')) {
                    return back()
                        ->with('upgrade_prompt', $violation['error'])
                        ->withErrors([$field => [$violation['error']['message']]]);
                }

                if (! $request->expectsJson()) {
                    throw ValidationException::withMessages([
                        $field => [$violation['error']['message']],
                    ]);
                }

                return response()->json($violation, 402);
            }
        }

        return $next($request);
    }
}
