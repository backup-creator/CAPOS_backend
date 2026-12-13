<?php

use App\Http\Middleware\AttachRequestContext;
use App\Http\Middleware\EnforcePlanEntitlement;
use App\Http\Middleware\EnforceTenantEntitlements;
use App\Http\Middleware\EnsureTenantNotSuspended;
use App\Http\Middleware\ForceHttps;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RequirePlatformAdmin;
use App\Http\Middleware\RequireTenantAdmin;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetTenantContext;
use App\Http\Middleware\TrackApiUsage;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->statefulApi();

        $trustedProxies = env('TRUSTED_PROXIES');
        $middleware->trustProxies(
            at: $trustedProxies === null
                ? '*'
                : ($trustedProxies === '*' ? '*' : array_filter(array_map('trim', explode(',', $trustedProxies)))),
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );
        $middleware->alias([
            'tenant.context' => SetTenantContext::class,
            'tenant.admin' => RequireTenantAdmin::class,
            'platform.admin' => RequirePlatformAdmin::class,
            'subscription.access' => EnforceTenantEntitlements::class,
            'tenant.quota' => EnforceTenantEntitlements::class,
            'api.usage' => TrackApiUsage::class,
            'tenant.suspended.guard' => EnsureTenantNotSuspended::class,
            'plan.entitlement' => EnforcePlanEntitlement::class,
        ]);
        $middleware->append([AttachRequestContext::class, SecurityHeaders::class, ForceHttps::class]);
        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $exception): bool => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->respond(function (Response $response): Response {
            $requestId = request()->attributes->get('request_id');
            if (is_string($requestId)) {
                $response->headers->set('X-Request-Id', $requestId);
            }

            return $response;
        });

        $exceptions->render(function (Throwable $exception, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return null;
            }

            if ($exception instanceof ValidationException
                || $exception instanceof AuthenticationException) {
                return null;
            }

            $status = $exception instanceof HttpExceptionInterface
                ? $exception->getStatusCode()
                : 500;
            if (! in_array($status, [403, 404, 500], true)) {
                return null;
            }

            return Inertia::render('errors/Status', [
                'status' => $status,
                'title' => [403 => 'Access denied', 404 => 'Page not found', 500 => 'Something went wrong'][$status],
                'message' => $status === 403
                    ? 'You do not have permission to access this page.'
                    : ($status === 404 ? 'The page you are looking for does not exist.' : 'Please try again later.'),
            ])->toResponse($request)->setStatusCode($status);
        });
    })->create();
