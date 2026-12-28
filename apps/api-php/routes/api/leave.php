<?php

use App\Http\Controllers\Api\V1\LeaveController;
use Illuminate\Support\Facades\Route;

/* Leave module (apps/api/src/leave/leave.controller.ts). */

Route::middleware('auth.jwt')->group(function () {
    Route::get('leave/types', [LeaveController::class, 'listTypes']);
    Route::get('me/leave/balances', [LeaveController::class, 'myBalances']);
    Route::post('me/leave/apply', [LeaveController::class, 'apply']);
    Route::get('me/leave/applications', [LeaveController::class, 'myApps']);
    Route::put('me/leave/applications/{id}/withdraw', [LeaveController::class, 'withdraw']);

    Route::get('leave/calendar', [LeaveController::class, 'calendar'])
        ->middleware('roles:SUPER_ADMIN,HR,ADMIN,EMPLOYEE');

    Route::middleware('roles:SUPER_ADMIN,HR,ADMIN')->group(function () {
        Route::get('employees/{employeeId}/leave/balances', [LeaveController::class, 'empBalances']);
        Route::get('leave/approvals', [LeaveController::class, 'queue']);
        Route::post('leave/approvals/{id}/review', [LeaveController::class, 'review']);
        Route::get('leave/balance-sheet', [LeaveController::class, 'balanceSheet']);
        Route::get('employees/{employeeId}/leave/ledger', [LeaveController::class, 'ledger']);
    });

    Route::middleware('roles:SUPER_ADMIN,HR')->group(function () {
        Route::post('leave/types/seed', [LeaveController::class, 'seedTypes']);
        Route::post('leave/accrual/run', [LeaveController::class, 'runAccrual']);
        Route::post('leave/carry-forward/run', [LeaveController::class, 'runCarry']);
        Route::post('leave/adjust', [LeaveController::class, 'adjust']);
        Route::post('leave/encash/{employeeId}', [LeaveController::class, 'encash']);
        Route::post('leave/applications/{id}/cancel', [LeaveController::class, 'hrCancel']);
    });
});
