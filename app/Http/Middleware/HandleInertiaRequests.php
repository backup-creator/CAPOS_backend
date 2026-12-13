<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\StoreAccessService;
use App\Services\TenantWorkspaceService;
use App\Services\WorkspaceThemeService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');
        $user = $request->user();
        $workspaceThemes = app(WorkspaceThemeService::class);
        $workspaceResolved = false;
        $selectedWorkspace = null;
        $workspaceForRequest = function () use (
            &$workspaceResolved,
            &$selectedWorkspace,
            $request,
            $user,
            $workspaceThemes,
        ): ?Tenant {
            if ($workspaceResolved) {
                return $selectedWorkspace;
            }

            $workspaceResolved = true;
            if (! ($user instanceof User) || $user->role === 'platform_admin') {
                return null;
            }

            $workspaceUuid = $request->hasSession()
                ? $request->session()->get('active_workspace_uuid')
                : null;
            $selectedWorkspace = $workspaceThemes->selectedWorkspace(
                $user,
                is_string($workspaceUuid) ? $workspaceUuid : null,
            );

            return $selectedWorkspace;
        };
        $saasStatus = null;
        $workspaces = [];
        $locationContextResolved = false;
        $locationContext = null;
        $locationContextForRequest = function () use (
            &$locationContextResolved,
            &$locationContext,
            $user,
        ): array {
            if ($locationContextResolved) {
                return $locationContext ?? ['stores' => [], 'selectedStoreUuid' => null];
            }

            $locationContextResolved = true;
            if (! ($user instanceof User)) {
                $locationContext = ['stores' => [], 'selectedStoreUuid' => null];

                return $locationContext;
            }

            $storeAccess = app(StoreAccessService::class);
            $stores = $storeAccess->storesFor($user)->orderBy('name')->get(['store_uuid', 'name']);
            $selectedStoreUuid = $storeAccess->selectedStoreUuid($user);
            if ($selectedStoreUuid === null && $stores->count() === 1) {
                $selectedStoreUuid = $stores->first()->store_uuid;
            }

            $locationContext = [
                'stores' => $stores->map(fn ($store): array => [
                    'store_uuid' => $store->store_uuid,
                    'name' => $store->name,
                ])->all(),
                'selectedStoreUuid' => $selectedStoreUuid,
            ];

            return $locationContext;
        };
        if ($user?->tenant_id) {
            $tenant = Tenant::withTrashed()->find($user->tenant_id);
            $account = $user->role === 'tenant_admin'
                ? app(TenantWorkspaceService::class)->rootForUser($user)
                : $tenant;
            $subscription = TenantSubscription::query()->where('tenant_id', $account?->id)->first();
            $saasStatus = [
                'tenant_status' => $tenant?->status,
                'subscription_status' => $subscription?->status,
                'grace_period_ends_at' => $subscription?->grace_period_ends_at?->toIso8601String(),
            ];
            if ($user->role === 'tenant_admin') {
                $workspaces = app(TenantWorkspaceService::class)
                    ->workspacesFor($user)
                    ->map(fn (Tenant $workspace): array => $workspace->only(['uuid', 'name', 'store_mode']))
                    ->all();
            }
        }

        return array_merge(parent::share($request), [
            'name' => config('app.name'),
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            'auth' => [
                'user' => $user,
            ],
            'workspaces' => $workspaces,
            'currentWorkspaceUuid' => fn () => $workspaceForRequest()?->uuid,
            'activeStoreContext' => fn () => $locationContextForRequest(),
            'workspaceTheme' => fn () => ($workspace = $workspaceForRequest())
                ? $workspaceThemes->themeFor($workspace)
                : 'default',
            'saasStatus' => $saasStatus,
            'flash' => [
                'upgradePrompt' => fn () => $request->session()->get('upgrade_prompt'),
                'categoryNotice' => fn () => $request->session()->get('category_notice'),
            ],
            'isMobileWebview' => (bool) $request->session()->get('ca_pos_mobile_webview', false)
                || str_contains($request->userAgent() ?? '', 'CA-POS-Mobile'),
        ]);
    }
}
