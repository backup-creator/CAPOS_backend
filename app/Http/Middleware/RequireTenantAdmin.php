<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class RequireTenantAdmin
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

        abort_unless(
            $user?->role === 'tenant_admin' && $user->is_active && $user->tenant_id,
            403,
        );

        return $next($request);
    }
}
