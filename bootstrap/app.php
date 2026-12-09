<?php

use App\Http\Controllers\HealthController;
use App\Http\Controllers\SelfServiceController;
use App\Http\Middleware\ApiTokenCan;
use App\Http\Middleware\ConsoleCan;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\RequireEmailAddress;
use App\Http\Middleware\RequireMailHealthy;
use App\Http\Middleware\RequireTwoFactor;
use App\Http\Middleware\SelfServiceIdentity;
use App\Http\Middleware\SessionCookieFollowsScheme;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ThrottleHealthProbe;
use App\Http\Middleware\TrustConfiguredProxies;
use App\Models\TrustedDevice;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // These public probes intentionally bypass the web middleware group.
            // Their dedicated limiter explicitly uses the persistent file cache,
            // never the configured default store (which can be database-backed).
            Route::get('/health/live', [HealthController::class, 'live'])->middleware('health-probe:live');
            Route::get('/health/ready', [HealthController::class, 'ready'])->middleware('health-probe:ready');

            // Self-service remote (docs/self-service-remote.md). Outside the web
            // group on purpose: no session, no cookie, no CSRF token. Identity
            // is the Cloudflare Access token, verified on every request
            // (SelfServiceIdentity). This path list is a contract: the
            // reverse proxy in front allows exactly these.
            Route::middleware(['throttle:240,1,my-all', 'self-service'])->group(function (): void {
                Route::get('/my', [SelfServiceController::class, 'show'])->middleware('throttle:60,1,my-page')->name('my.show');
                Route::post('/my/start', [SelfServiceController::class, 'start'])->middleware('throttle:20,1,my-start')->name('my.start');
                Route::post('/my/ping', [SelfServiceController::class, 'ping'])->middleware('throttle:60,1,my-ping')->name('my.ping');
                Route::post('/my/end', [SelfServiceController::class, 'end'])->middleware('throttle:60,1,my-end')->name('my.end');
                Route::post('/my/password', [SelfServiceController::class, 'password'])->middleware('throttle:30,1,my-password')->name('my.password');
            });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'admin' => EnsureAdmin::class,
            'api-token-can' => ApiTokenCan::class,
            // Delegated console roles (PLAN D4). `admin` stays the super-admin
            // gate; `console-can` is the per-area one.
            'console-can' => ConsoleCan::class,
            'health-probe' => ThrottleHealthProbe::class,
            'self-service' => SelfServiceIdentity::class,
        ]);
        $middleware->prependToGroup('web', SessionCookieFollowsScheme::class);
        $middleware->appendToGroup('web', SetLocale::class);
        $middleware->appendToGroup('web', EnsureUserIsActive::class);
        // 2FA enrollment enforcement runs after the active-user check.
        $middleware->appendToGroup('web', RequireTwoFactor::class);
        $middleware->appendToGroup('web', RequireEmailAddress::class);
        $middleware->appendToGroup('web', RequireMailHealthy::class);

        // The trusted-device cookie (PLAN D1) is an opaque random id whose
        // sha256 is what the server actually checks, so encrypting it buys
        // nothing — and leaving it in the clear keeps the value stable for
        // anything that has to read it back verbatim.
        $middleware->encryptCookies(except: [TrustedDevice::COOKIE]);

        // Honor X-Forwarded-* from a TLS-terminating reverse proxy (Traefik,
        // Caddy, nginx-proxy-manager, Cloudflare, …). Without this Laravel sees
        // the plain-HTTP hop from the proxy and generates http:// asset URLs,
        // which browsers block as mixed content on an https page.
        //
        // The proxy list and the header policy live in TrustConfiguredProxies /
        // config/trustedproxy.php, NOT here: this closure runs outside a config
        // file, where env() returns null once `config:cache` has run — which
        // the Docker image does on every start. Configuring it
        // here meant TRUSTED_PROXIES in .env was silently ignored in production
        // (reported in #7).
        $middleware->replace(
            TrustProxies::class,
            TrustConfiguredProxies::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The web client's address-book sign-in is fetched by the session
        // worker: a sign-in redirect or an HTML error page means nothing there.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*', 'webclient/address-book-password')
                || ($request->is('my/*') && $request->isMethod('POST')),
        );

        // HTTPS-only cookies over plain HTTP: the browser drops the session
        // cookie, so every form POST fails CSRF with a bare 419. Send the user
        // back to the login page, which says why (#78).
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() === 419 && SessionCookieFollowsScheme::blocksSignIn($request) && ! $request->expectsJson()) {
                return redirect()->route('login');
            }
        });
    })->create();
