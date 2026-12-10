<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Models\User;
use App\Services\PosPinService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class MobileAdminBridgeController extends Controller
{
    private const TOKEN_TTL_SECONDS = 60;

    /**
     * @var array<string, string>
     */
    private const TARGETS = [
        '/dashboard' => '/dashboard',
        '/products' => '/products',
        '/inventory' => '/inventory',
        '/sales' => '/sales',
        '/reports' => '/eod-reports',
        '/settings' => '/store-settings',
    ];

    public function issue(Request $request, PosPinService $pins): JsonResponse
    {
        $data = $request->validate([
            'pin' => ['required', 'digits_between:4,6'],
            'target' => ['nullable', 'string'],
        ]);
        $tenantId = $request->user()->tenant_id;

        if (! $tenantId) {
            abort(403, 'A tenant Owner or Manager PIN is required.');
        }

        $manager = $pins->matchingUsers($data['pin'])->first(
            fn (User $candidate): bool => (int) $candidate->tenant_id === (int) $tenantId
                && in_array($candidate->role, ['tenant_admin', 'manager'], true),
        );

        if (! $manager) {
            abort(403, 'A valid active Owner or Manager PIN is required.');
        }

        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);

        Cache::put($this->cacheKey($tokenHash), [
            'user_id' => $manager->id,
            'tenant_id' => (int) $tenantId,
            'target' => self::TARGETS[$data['target'] ?? '/dashboard'] ?? '/dashboard',
        ], now()->addSeconds(self::TOKEN_TTL_SECONDS));

        return response()->json([
            'bridge_url' => rtrim((string) config('app.url'), '/')
                .route('mobile-bridge.login', ['token' => $rawToken], false),
            'expires_in' => self::TOKEN_TTL_SECONDS,
        ])->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function login(Request $request): Response
    {
        $rawToken = $request->query('token');
        if (! is_string($rawToken) || preg_match('/\A[a-f0-9]{64}\z/', $rawToken) !== 1) {
            return $this->expiredResponse($request);
        }

        $tokenHash = hash('sha256', $rawToken);
        $cacheKey = $this->cacheKey($tokenHash);

        try {
            $bridge = Cache::lock($cacheKey.':consume-lock', 10)
                ->block(5, fn (): mixed => Cache::pull($cacheKey));
        } catch (LockTimeoutException) {
            return $this->expiredResponse($request);
        }

        if (! is_array($bridge)
            || ! isset($bridge['user_id'], $bridge['tenant_id'], $bridge['target'])
            || ! is_string($bridge['target'])) {
            return $this->expiredResponse($request);
        }

        $user = User::withoutGlobalScopes()
            ->whereKey($bridge['user_id'])
            ->where('tenant_id', $bridge['tenant_id'])
            ->where('is_active', true)
            ->whereIn('role', ['tenant_admin', 'manager'])
            ->first();
        $tenant = Tenant::query()->whereKey($bridge['tenant_id'])->where('status', 'active')->first();

        if (! $user || ! $tenant) {
            return $this->expiredResponse($request);
        }

        Auth::guard('web')->login($user);
        Auth::shouldUse('web');
        $request->session()->regenerate();
        $request->session()->put('ca_pos_mobile_webview', true);

        $target = in_array($bridge['target'], self::TARGETS, true)
            ? $bridge['target']
            : '/dashboard';

        $response = redirect()->to($target);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    private function cacheKey(string $tokenHash): string
    {
        return 'mobile-admin-bridge:'.$tokenHash;
    }

    private function expiredResponse(Request $request): Response
    {
        $response = Inertia::render('errors/Status', [
            'status' => 403,
            'title' => 'Mobile admin link expired',
            'message' => 'This link is invalid, expired, or already used. Request a new link from the CA-POS mobile app.',
        ])->toResponse($request);
        $response->setStatusCode(403);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
