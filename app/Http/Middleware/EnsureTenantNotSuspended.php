<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantNotSuspended
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user?->tenant_id) {
            return $next($request);
        }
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
