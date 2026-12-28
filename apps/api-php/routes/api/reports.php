<?php

use App\Http\Controllers\Api\V1\ReportsController;
use Illuminate\Support\Facades\Route;

/* Reports and balance sheets (apps/api/src/reports/reports.controller.ts). */

Route::middleware('auth.jwt')->group(function () {
    Route::middleware('roles:SUPER_ADMIN,HR,ADMIN')->group(function () {
        Route::get('reports/attendance', [ReportsController::class, 'attendance']);
        Route::get('reports/leave', [ReportsController::class, 'leave']);
        Route::get('reports/payroll', [ReportsController::class, 'payroll']);
        Route::get('reports/employee', [ReportsController::class, 'employee']);
        Route::get('reports/department', [ReportsController::class, 'department']);
        Route::get('reports/cost', [ReportsController::class, 'cost']);
        Route::get('reports/compliance', [ReportsController::class, 'compliance']);
        Route::get('balance-sheets/{kind}', [ReportsController::class, 'balance']);
        Route::get('reports/{kind}/export/{format}', [ReportsController::class, 'export'])->where('format', 'excel|csv|pdf');
        Route::get('balance-sheets/{kind}/export/{format}', [ReportsController::class, 'export'])->where('format', 'excel|csv|pdf');
    });
    Route::middleware('roles:SUPER_ADMIN,HR')->group(function () {
        Route::get('reports/audit', [ReportsController::class, 'audit']);
        Route::post('reports/{kind}/export/email', [ReportsController::class, 'email']);
        Route::post('balance-sheets/{kind}/export/email', [ReportsController::class, 'email']);
    });
});
