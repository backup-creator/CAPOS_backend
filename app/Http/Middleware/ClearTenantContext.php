<?php

namespace App\Http\Middleware;

use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ClearTenantContext
{
    public function handle(Request $request, Closure $next): Response
    {
        return app(TenantContext::class)->run(null, fn (): Response => $next($request));
    }
}
