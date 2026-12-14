<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMobileBackofficeCapability
{
    public function handle(Request $request, Closure $next, string $capability): Response
    {
        $role = $request->user()?->role;
        $allowed = match ($capability) {
            'catalog', 'stock' => in_array($role, ['tenant_admin', 'manager'], true),
            'staff' => $role === 'tenant_admin',
            default => false,
        };
        abort_unless($allowed, 403);

        return $next($request);
    }
}
