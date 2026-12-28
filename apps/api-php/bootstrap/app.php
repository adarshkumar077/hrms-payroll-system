<?php

use App\Exceptions\ApiExceptionRenderer;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        apiPrefix: 'api/v1',
        then: function (): void {
            // One-time shared-hosting installer (see routes/install.php).
            \Illuminate\Support\Facades\Route::group([], base_path('routes/install.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Stateless token API: no sessions/cookies middleware on the api group.
        $middleware->alias([
            'jwt' => \App\Http\Middleware\JwtAuthenticate::class,
            'roles' => \App\Http\Middleware\RequireRoles::class,
            'ip.allowlist' => \App\Http\Middleware\EnforceIpAllowlist::class,
            'auth.throttle' => \App\Http\Middleware\ThrottleAuthRoute::class,
        ]);
        // `auth.jwt` = Nest's global guard chain for authenticated routes:
        // JwtAuthGuard → PasswordChangeGuard → (RolesGuard) → IpAllowlistGuard → Require2faGuard.
        $middleware->group('auth.jwt', [
            \App\Http\Middleware\JwtAuthenticate::class,
            \App\Http\Middleware\EnforcePasswordChange::class,
            \App\Http\Middleware\EnforceIpAllowlist::class,
            \App\Http\Middleware\Require2fa::class,
        ]);
        // Keep Nest's order when a route adds `roles:...` after `auth.jwt`.
        $middleware->appendToPriorityList(\Illuminate\Routing\Middleware\SubstituteBindings::class, \App\Http\Middleware\JwtAuthenticate::class);
        $middleware->appendToPriorityList(\App\Http\Middleware\JwtAuthenticate::class, \App\Http\Middleware\EnforcePasswordChange::class);
        $middleware->appendToPriorityList(\App\Http\Middleware\EnforcePasswordChange::class, \App\Http\Middleware\RequireRoles::class);
        $middleware->appendToPriorityList(\App\Http\Middleware\RequireRoles::class, \App\Http\Middleware\EnforceIpAllowlist::class);
        $middleware->appendToPriorityList(\App\Http\Middleware\EnforceIpAllowlist::class, \App\Http\Middleware\Require2fa::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Always JSON for the API; shape mirrors Nest's AllExceptionsFilter.
        $exceptions->shouldRenderJsonWhen(fn (Request $request, Throwable $e) => $request->is('api/*') || $request->expectsJson());
        $exceptions->render(function (Throwable $e, Request $request) {
            if ($request->is('api/*')) {
                return ApiExceptionRenderer::render($e, $request);
            }
        });
    })->create();
