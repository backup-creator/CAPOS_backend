<?php

namespace App\Http\Middleware;

use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AttachRequestContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $candidate = $request->header('X-Request-Id');
        $requestId = is_string($candidate) && Str::isUuid($candidate)
            ? $candidate
            : (string) Str::uuid();
        $request->attributes->set('request_id', $requestId);

        $this->attachLogContext($request, app(TenantContext::class)->id());

        try {
            $response = $next($request);
            $response->headers->set('X-Request-Id', $requestId);

            return $response;
        } finally {
            Log::withoutContext(['request_id', 'tenant_id']);
            Log::withoutContext(['user_id', 'route', 'method']);
        }
    }

    public function attachLogContext(Request $request, ?int $tenantId = null): void
    {
        $user = $request->user();
        Log::withContext([
            'request_id' => $request->attributes->get('request_id'),
            'tenant_id' => null,
        ]);

        Log::withContext([
            'request_id' => $request->attributes->get('request_id'),
            'tenant_id' => $tenantId ?? $user?->tenant_id,
            'user_id' => $user?->getAuthIdentifier(),
            'route' => $request->route()?->getName() ?? $request->path(),
            'method' => $request->method(),
        ]);
    }
}
