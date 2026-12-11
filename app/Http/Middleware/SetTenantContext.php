<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class SetTenantContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user) {
            Log::withContext([
                'request_id' => $request->attributes->get('request_id'),
                'tenant_id' => $user->tenant_id,
                'user_id' => $user->getAuthIdentifier(),
                'route' => $request->route()?->getName() ?? $request->path(),
                'method' => $request->method(),
            ]);
        }

        abort_unless($user && $user->is_active && $user->role !== 'platform_admin' && $user->tenant_id, 403);

        $tenantId = (int) $user->tenant_id;
        Log::withContext(['tenant_id' => $tenantId]);

        $tenant = Tenant::query()->findOrFail($tenantId);
        abort_unless($tenant->status === 'active', 403, 'This workspace is suspended or scheduled for deletion.');

        $context = app(TenantContext::class);
        $previousId = $context->id();
        $context->set($tenantId);

        try {
            return $next($request);
        } finally {
            $context->set($previousId);
        }
    }
}
