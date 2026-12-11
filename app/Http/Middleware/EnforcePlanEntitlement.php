<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Services\SaaS\PlanEntitlementService;
use Closure;
use Illuminate\Http\Request;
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
        $currentUsage = $service->incrementApiUsage($tenant);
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
        if ($apiLimit !== null && $currentUsage > $apiLimit) {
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
                return response()->json($violation, 402);
            }
        }

        return $next($request);
    }
}
