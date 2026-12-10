<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\EnforceTenantEntitlements;
use App\Http\Middleware\ForceHttps;
use App\Http\Middleware\RequirePlatformAdmin;
use App\Http\Middleware\RequireTenantAdmin;
use App\Http\Middleware\RequestCorrelation;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetTenantContext;
use App\Http\Middleware\TrackApiUsage;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $trustedProxies = env('TRUSTED_PROXIES');
        $middleware->trustProxies(
            at: $trustedProxies ? array_map('trim', explode(',', $trustedProxies)) : null,
            headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_HOST
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_PORT
                | \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO,
        );
        $middleware->alias([
            'tenant.context' => SetTenantContext::class,
            'tenant.admin' => RequireTenantAdmin::class,
            'platform.admin' => RequirePlatformAdmin::class,
            'subscription.access' => EnforceTenantEntitlements::class,
            'tenant.quota' => EnforceTenantEntitlements::class,
            'api.usage' => TrackApiUsage::class,
        ]);
        $middleware->append([RequestCorrelation::class, SecurityHeaders::class, ForceHttps::class]);
        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (\Throwable $exception, \Illuminate\Http\Request $request) {
            if ($request->expectsJson()) {
                return null;
            }

            if ($exception instanceof \Illuminate\Validation\ValidationException
                || $exception instanceof \Illuminate\Auth\AuthenticationException) {
                return null;
            }

            $status = $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                ? $exception->getStatusCode()
                : 500;
            if (! in_array($status, [403, 404, 500], true)) {
                return null;
            }

            return \Inertia\Inertia::render('errors/Status', [
                'status' => $status,
                'title' => [403 => 'Access denied', 404 => 'Page not found', 500 => 'Something went wrong'][$status],
                'message' => $status === 403
                    ? 'You do not have permission to access this page.'
                    : ($status === 404 ? 'The page you are looking for does not exist.' : 'Please try again later.'),
            ])->toResponse($request)->setStatusCode($status);
        });
    })->create();
