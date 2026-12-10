<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Services\EntitlementService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforceTenantEntitlements
{
    public function handle(Request $request, Closure $next, string $quota = ''): Response
    {
        $tenant = Tenant::query()->findOrFail($request->user()->tenant_id);
        $entitlements = app(EntitlementService::class);
        $entitlements->assertUsable($tenant);

        if ($quota === 'api') {
            $entitlements->assertApiCapacity($tenant);
        } elseif ($quota === 'user') {
            $entitlements->assertUserCapacity($tenant);
        }

        return $next($request);
    }
}
