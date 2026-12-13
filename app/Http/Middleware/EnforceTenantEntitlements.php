<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Services\EntitlementService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class EnforceTenantEntitlements
{
    public function handle(Request $request, Closure $next, string $quota = ''): Response
    {
        $tenant = Tenant::query()->findOrFail($request->user()->tenant_id);
        $entitlements = app(EntitlementService::class);
        try {
            $entitlements->assertUsable($tenant);
        } catch (ValidationException $exception) {
            if ($request->expectsJson() || $request->is('api/*')) {
                throw $exception;
            }

            if ($request->user()->role !== 'tenant_admin') {
                abort(403, 'Workspace access is paused. Contact your workspace administrator.');
            }

            return redirect()->route('billing')->withErrors($exception->errors());
        }

        if ($quota === 'api') {
            $entitlements->assertApiCapacity($tenant);
        } elseif ($quota === 'user') {
            $entitlements->assertUserCapacity($tenant);
        }

        return $next($request);
    }
}
