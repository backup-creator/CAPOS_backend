<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantNotSuspended
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user?->tenant_id) {
            return $next($request);
        }
        Log::withContext([
            'request_id' => $request->attributes->get('request_id'),
            'tenant_id' => $user->tenant_id,
            'user_id' => $user->getAuthIdentifier(),
            'route' => $request->route()?->getName() ?? $request->path(),
            'method' => $request->method(),
        ]);

        $tenant = Tenant::withTrashed()->find($user->tenant_id);
        if ($tenant && ($tenant->trashed() || in_array($tenant->status, ['suspended', 'deleted'], true))) {
            return response()->json([
                'error' => [
                    'code' => 'TENANT_SUSPENDED',
                    'message' => $tenant->trashed() || $tenant->status === 'deleted'
                        ? 'This tenant account has been deleted.'
                        : 'This tenant is suspended.',
                ],
            ], 403);
        }

        return $next($request);
    }
}
