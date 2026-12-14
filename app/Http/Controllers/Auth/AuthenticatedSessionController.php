<?php

namespace App\Http\Controllers\Auth;

use App\Filament\Pages\PlatformDashboard;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Show the login page.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $user = $request->user();
        if (! $user->is_active) {
            Auth::guard('web')->logout();
            throw ValidationException::withMessages([
                'email' => ['The provided credentials are invalid.'],
            ]);
        }

        if ($user->role !== 'platform_admin') {
            $tenant = Tenant::query()->find($user->tenant_id);
            if (! $tenant || $tenant->status !== 'active') {
                Auth::guard('web')->logout();
                throw ValidationException::withMessages([
                    'email' => ['This workspace is suspended or scheduled for deletion.'],
                ]);
            }
        }

        $request->session()->regenerate();

        if ($user->role === 'platform_admin') {
            return redirect()->to(PlatformDashboard::getUrl(isAbsolute: false, panel: 'admin'));
        }

        if ($user->role === 'tenant_user') {
            return redirect()->route('pos.terminal');
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
