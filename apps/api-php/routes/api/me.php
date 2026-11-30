<?php

use App\Http\Controllers\Api\V1\MeController;
use Illuminate\Support\Facades\Route;

/* ESS aggregation routes (apps/api/src/aggregation/aggregation.controller.ts, `me*` only). */

Route::middleware('auth.jwt')->group(function () {
    Route::middleware('roles:EMPLOYEE,ADMIN,HR,SUPER_ADMIN')->group(function () {
        Route::get('me', [MeController::class, 'home']);
        Route::get('me/attendance', [MeController::class, 'attendance']);
        Route::get('me/payslips', [MeController::class, 'payslips']);
        Route::get('me/reports', [MeController::class, 'reports']);
        Route::patch('me/profile', [MeController::class, 'patchProfile']);
        Route::put('me/profile', [MeController::class, 'patchProfile']);
        Route::get('me/salary', [MeController::class, 'salary']);
        Route::get('me/deposits', [MeController::class, 'deposits']);
        Route::get('me/loans', [MeController::class, 'loans']);
        Route::get('me/advances', [MeController::class, 'advances']);
    });
    Route::middleware('roles:EMPLOYEE,ADMIN,HR')->group(function () {
        Route::post('me/attendance/punch', [MeController::class, 'alias'])->defaults('target', 'me/attendance/mark');
        Route::post('me/leaves', [MeController::class, 'alias'])->defaults('target', 'me/leave/apply');
    });
});
