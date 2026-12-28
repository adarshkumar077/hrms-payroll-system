<?php

use App\Http\Controllers\Api\V1\AttendanceController;
use Illuminate\Support\Facades\Route;

/*
| Attendance module (apps/api/src/attendance/attendance.controller.ts). Paths, verbs and roles
| mirror the Nest controller. Public: the biometric webhook (shared-secret auth) and the signed
| selfie link (HMAC-signed, short-lived).
*/

Route::post('integrations/biometric/{companyId}/webhook', [AttendanceController::class, 'biometricWebhook']);
Route::get('storage/object', [AttendanceController::class, 'storageObject']);

Route::middleware('auth.jwt')->group(function () {
    Route::post('me/attendance/mark', [AttendanceController::class, 'mark']);
    Route::get('me/attendance/summary', [AttendanceController::class, 'mySummary']);
    Route::get('me/attendance/calendar', [AttendanceController::class, 'myCalendar']);

    // Any authenticated user (scoped to self inside the service)
    Route::get('attendance/sheet', [AttendanceController::class, 'sheet']);
    Route::get('attendance/ledger', [\App\Http\Controllers\Api\V1\LedgerController::class, 'show']);
    Route::get('attendance/sheet/export/excel', [AttendanceController::class, 'exportSheetExcel']);
    Route::get('attendance/records/{employeeId}/{date}', [AttendanceController::class, 'recordDetail']);

    Route::middleware('roles:SUPER_ADMIN,HR,ADMIN')->group(function () {
        Route::get('attendance/console', [AttendanceController::class, 'console']);
        Route::get('attendance/monthly', [AttendanceController::class, 'monthly']);
        Route::post('attendance/system-logout/run', [AttendanceController::class, 'runSystemLogout']);
        Route::get('attendance/audit', [AttendanceController::class, 'audit']);
        Route::get('attendance/biometric-devices', [AttendanceController::class, 'devices']);
        Route::get('attendance/team', [AttendanceController::class, 'team']);
        Route::put('attendance/{employeeId}/{date}', [AttendanceController::class, 'correct']);
    });

    Route::middleware('roles:SUPER_ADMIN,HR')->group(function () {
        Route::post('attendance/manual', [AttendanceController::class, 'manualMark']);
        Route::get('attendance/counters', [AttendanceController::class, 'counters']);
    });
});
