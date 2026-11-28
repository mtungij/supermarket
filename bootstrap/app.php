<?php

use App\Http\Middleware\EnsureEmailIsVerifiedWhenEnabled;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\ForceHttps;
use App\Http\Middleware\ResolveTenantContext;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\VerifyPosDevice;
use App\Support\Tenancy\TenantViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // offline POS shell, service worker and manifest: no session, no tenant data
        then: fn () => Route::group([], base_path('routes/pwa.php')),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind Traefik: trust X-Forwarded-Proto/For/Host/Port from the
        // proxy network only (list: config app.trusted_proxies, applied in
        // AppServiceProvider), so HTTPS and the real client IP are seen.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO);

        // https:// URLs, Secure cookies and HSTS in production (before sessions start).
        $middleware->prepend(ForceHttps::class);

        $middleware->web(append: [
            EnsureUserIsActive::class,
            SetLocale::class,
        ]);

        // Offline sales sync is authenticated by the session AND an HMAC signature made with a
        // non-extractable key only this origin's till holds; a cross-site request cannot forge it,
        // and the offline shell (cached, no CSRF token) must be able to sync when the network returns.
        $middleware->validateCsrfTokens(except: ['pos/offline/sales', 'pos/offline/sales/status', 'pos/offline/unlock-events']);

        $middleware->alias([
            'tenant' => ResolveTenantContext::class,
            'platform' => EnsurePlatformAdmin::class,
            'verified.optional' => EnsureEmailIsVerifiedWhenEnabled::class,
            'pos.device' => VerifyPosDevice::class,
        ]);

        // The tenant context must exist BEFORE route model binding runs,
        // so bound models ({branch}, ...) are resolved through the
        // tenant-scoped query (another company's id => 404).
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: ResolveTenantContext::class,
        );

        // Deactivated users are logged out before anything else runs.
        $middleware->prependToPriorityList(
            before: ResolveTenantContext::class,
            prepend: EnsureUserIsActive::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Cross-tenant attempts are reported and answered with a generic 403.
        $exceptions->render(function (TenantViolationException $e, Request $request) {
            return $request->expectsJson()
                ? response()->json(['message' => __('This action is unauthorized.')], 403)
                : abort(403);
        });
    })->create();
