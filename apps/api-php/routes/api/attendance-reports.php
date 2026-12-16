<?php

use App\Http\Controllers\Api\V1\AttendanceReportsController;
use App\Services\Reports\AttendanceReports;
use Illuminate\Support\Facades\Route;

/* Super Admin attendance dashboard + ledger-based attendance/payroll reports (docs/ATTENDANCE-PAYROLL-RULES.md). */

Route::middleware(['auth.jwt', 'roles:SUPER_ADMIN,HR,ADMIN'])->group(function () {
    $kinds = implode('|', AttendanceReports::KINDS);
    Route::get('attendance/dashboard/today', [AttendanceReportsController::class, 'dashboard']);
    Route::get('reports/attendance/{kind}', [AttendanceReportsController::class, 'show'])->where('kind', $kinds);
    Route::get('reports/attendance/{kind}/export/{format}', [AttendanceReportsController::class, 'export'])
        ->where('kind', $kinds)->where('format', 'excel|pdf');
});
