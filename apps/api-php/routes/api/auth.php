<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Middleware\EnforcePasswordChange;
use Illuminate\Support\Facades\Route;

/*
| /api/v1/auth/* — port of apps/api/src/auth/auth.controller.ts.
| Public routes (Nest @Public) carry only the per-IP throttle and the public IP allowlist check
| (body companyId). Authenticated routes use `auth.jwt`, the middleware group that also runs the
| password-change, IP-allowlist and 2FA guards. Throttle limits mirror common/rate-limits.ts;
| `auth.throttle:<limit>,<name>` keeps a separate per-IP counter per route.
*/

$limit = fn (string $key, int $fallback) => max(1, (int) config("auth.eitf.{$key}", $fallback) ?: $fallback);

Route::prefix('auth')->group(function () use ($limit) {
    Route::middleware('ip.allowlist')->group(function () use ($limit) {
        Route::get('otp/status', [AuthController::class, 'otpStatus']);
        Route::post('otp/request', [AuthController::class, 'requestOtp'])
            ->middleware('auth.throttle:'.$limit('otp_request_per_minute', 30).',auth-otp-request');
        Route::post('otp/verify', [AuthController::class, 'verifyOtp'])
            ->middleware('auth.throttle:'.$limit('otp_verify_per_minute', 60).',auth-otp-verify');
        Route::get('setup/status', [AuthController::class, 'setupStatus']);
        Route::post('setup/super-admin', [AuthController::class, 'setupSuperAdmin'])
            ->middleware('auth.throttle:3,auth-setup');
        Route::post('login', [AuthController::class, 'login'])
            ->middleware('auth.throttle:'.$limit('login_per_minute', 60).',auth-login');
        EnforcePasswordChange::allow(
            Route::post('refresh', [AuthController::class, 'refresh'])
                ->middleware('auth.throttle:'.$limit('refresh_per_minute', 120).',auth-refresh'),
        );
    });

    Route::middleware('auth.jwt')->group(function () {
        EnforcePasswordChange::allow(Route::post('logout', [AuthController::class, 'logout']));
        EnforcePasswordChange::allow(Route::get('me', [AuthController::class, 'me']));
        Route::post('2fa/setup', [AuthController::class, 'setup2fa']);
        Route::post('2fa/confirm', [AuthController::class, 'confirm2fa']);
        EnforcePasswordChange::allow(Route::post('password/change', [AuthController::class, 'changePassword']));
        Route::post('username/change', [AuthController::class, 'changeUsername']);

        Route::middleware('roles:SUPER_ADMIN')->group(function () {
            Route::get('admin-users', [AuthController::class, 'listAdminUsers']);
            Route::post('admin-users', [AuthController::class, 'createAdminUser']);
            Route::delete('admin-users/{id}', [AuthController::class, 'deactivateAdminUser']);
        });
    });
});
