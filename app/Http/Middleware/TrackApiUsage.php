<?php

namespace App\Http\Middleware;

use App\Models\ApiUsageLog;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TrackApiUsage
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $user = $request->user();

        if ($user?->tenant_id) {
            ApiUsageLog::create([
                'user_id' => $user->id,
                'method' => $request->method(),
                'route' => substr($request->route()?->uri() ?? $request->path(), 0, 255),
                'status_code' => $response->getStatusCode(),
                'request_id' => $request->attributes->get('request_id'),
            ]);
        }

        return $response;
    }
}
