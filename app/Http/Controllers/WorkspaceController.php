<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Services\SaaS\PlanEntitlementService;
use App\Services\TenantWorkspaceService;
use App\Support\StoreArchetypes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class WorkspaceController extends Controller
{
    public function index(
        Request $request,
        TenantWorkspaceService $workspaces,
        PlanEntitlementService $entitlements,
    ): Response {
        $tenant = Tenant::query()->findOrFail($request->user()->tenant_id);

        return Inertia::render('Workspaces/Index', [
            'workspaces' => $workspaces->workspacesFor($request->user()),
            'currentWorkspaceUuid' => $tenant->uuid,
            'usage' => $entitlements->usage($tenant),
            'limits' => [
                ...$entitlements->plan($tenant)['limits'],
                'max_stores' => $entitlements->effectiveLimit($tenant, 'max_stores'),
            ],
            'storeAddonMonthlyPriceCentavos' => (int) config(
                'capos_plans.cloud_premium.store_addon_monthly_price_centavos',
                0,
            ),
        ]);
    }

    public function store(Request $request, TenantWorkspaceService $workspaces): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'store_mode' => ['required', Rule::in(array_keys(StoreArchetypes::presets()))],
        ]);
        $workspace = $workspaces->create($request->user(), $data['name'], $data['store_mode']);
        $request->session()->put('active_workspace_uuid', $workspace->uuid);

        return to_route('dashboard')->with('success', 'Business workspace created.');
    }

    public function switch(Request $request, TenantWorkspaceService $workspaces): RedirectResponse
    {
        $data = $request->validate([
            'workspace_uuid' => ['required', 'uuid'],
            'return_to' => ['nullable', 'string', 'max:2048'],
        ]);
        $workspace = $workspaces->resolve($request->user(), $data['workspace_uuid']);
        $request->session()->put('active_workspace_uuid', $workspace->uuid);

        return redirect()->to($this->safeReturnPath($data['return_to'] ?? null))
            ->with('success', 'Business workspace switched.');
    }

    private function safeReturnPath(?string $returnTo): string
    {
        if (
            $returnTo === null
            || ! str_starts_with($returnTo, '/')
            || str_starts_with($returnTo, '//')
            || str_contains($returnTo, '\\')
            || str_contains($returnTo, "\r")
            || str_contains($returnTo, "\n")
        ) {
            return route('dashboard');
        }

        $components = parse_url($returnTo);
        if ($components === false || isset($components['scheme']) || isset($components['host'])) {
            return route('dashboard');
        }

        return $returnTo;
    }
}
