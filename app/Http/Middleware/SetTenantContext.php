<?php

namespace App\Http\Middleware;

use App\Models\Store;
use App\Models\Tenant;
use App\Services\TenantWorkspaceService;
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
        $homeTenantId = $user?->homeTenantId();
        if ($user) {
            Log::withContext([
                'request_id' => $request->attributes->get('request_id'),
                'tenant_id' => $homeTenantId,
                'user_id' => $user->getAuthIdentifier(),
                'route' => $request->route()?->getName() ?? $request->path(),
                'method' => $request->method(),
            ]);
        }

        abort_unless($user && $user->is_active && $user->role !== 'platform_admin' && $homeTenantId, 403);

        $requestedWorkspaceUuid = $request->header('X-Workspace-UUID')
            ?? $request->input('workspace_uuid');
        $sessionWorkspaceUuid = $request->hasSession()
            ? $request->session()->get('active_workspace_uuid')
            : null;
        $workspaceUuid = $requestedWorkspaceUuid ?? $sessionWorkspaceUuid;
        if ($requestedWorkspaceUuid === null
            && is_string($sessionWorkspaceUuid)
            && ! Tenant::query()->where('uuid', $sessionWorkspaceUuid)->exists()) {
            $request->session()->forget('active_workspace_uuid');
            $workspaceUuid = null;
        }

        $workspaceService = app(TenantWorkspaceService::class);
        $account = $workspaceService->rootForUser($user);

        if (! $workspaceUuid) {
            $storeUuid = $request->input('store_uuid') ?? $request->query('store_uuid');
            if (is_string($storeUuid)) {
                $storeTenantId = Store::query()->where('store_uuid', $storeUuid)->value('tenant_id');
                $accountTenantIds = $user->role === 'tenant_admin'
                    ? $workspaceService->tenantIdsForAccount($account)
                    : [(int) $homeTenantId];

                if ($storeTenantId !== null && in_array((int) $storeTenantId, $accountTenantIds, true)) {
                    $workspaceUuid = Tenant::query()->whereKey($storeTenantId)->value('uuid');
                }
            }
        }

        abort_unless($account->status === 'active', 403, 'This owner account is suspended or scheduled for deletion.');
        $workspace = $workspaceService->resolve(
            $user,
            is_string($workspaceUuid) ? $workspaceUuid : null,
        );
        $user->setActiveTenantId((int) $workspace->id);

        $tenantId = (int) $workspace->id;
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
