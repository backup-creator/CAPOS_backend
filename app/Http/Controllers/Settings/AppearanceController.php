<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\WorkspaceThemeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AppearanceController extends Controller
{
    public function edit(Request $request, WorkspaceThemeService $themes): Response
    {
        $user = $request->user();
        $workspace = $user instanceof User
            ? $themes->selectedWorkspace($user, $this->sessionWorkspaceUuid($request))
            : null;

        return Inertia::render('settings/Appearance', [
            'workspaceTheme' => $workspace ? $themes->themeFor($workspace) : 'default',
            'workspaceName' => $workspace?->name,
            'canManageWorkspaceTheme' => $user instanceof User
                && $user->role === 'tenant_admin'
                && $workspace !== null,
            'canUsePremiumThemes' => $workspace !== null && $themes->canUsePremiumThemes($workspace),
            'workspaceThemes' => $themes->options(),
        ]);
    }

    public function update(Request $request, WorkspaceThemeService $themes): RedirectResponse
    {
        $data = $request->validate([
            'theme_key' => ['required', Rule::in($themes->themeKeys())],
        ]);

        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $workspace = $themes->selectedWorkspace($user, $this->sessionWorkspaceUuid($request));
        abort_if($workspace === null, 403);

        if ($data['theme_key'] !== 'default') {
            $violation = $themes->premiumThemesViolation($workspace);
            if ($violation !== null) {
                return to_route('appearance')
                    ->with('upgrade_prompt', $violation['error'])
                    ->withErrors([
                        'theme_key' => ['Premium templates require a Cloud Premium plan.'],
                    ]);
            }
        }

        $themes->updateTheme($workspace, $data['theme_key']);

        return to_route('appearance');
    }

    private function sessionWorkspaceUuid(Request $request): ?string
    {
        $workspaceUuid = $request->session()->get('active_workspace_uuid');

        return is_string($workspaceUuid) ? $workspaceUuid : null;
    }
}
