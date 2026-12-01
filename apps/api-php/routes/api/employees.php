<?php

use App\Http\Controllers\Api\V1\EmployeesController as E;
use Illuminate\Support\Facades\Route;

// Port of apps/api/src/employees/employees.controller.ts
Route::middleware('auth.jwt')->group(function () {
    $any = 'roles:SUPER_ADMIN,HR,ADMIN';
    $hr = 'roles:SUPER_ADMIN,HR';
    $self = 'roles:SUPER_ADMIN,HR,ADMIN,EMPLOYEE';

    Route::get('employees', [E::class, 'index'])->middleware($any);
    Route::post('employees', [E::class, 'store'])->middleware($hr);
    Route::get('employees/next-code', [E::class, 'nextCode'])->middleware($hr);
    Route::get('employees/check-code', [E::class, 'checkCode'])->middleware($hr);
    Route::get('employees/{id}', [E::class, 'show'])->middleware($any);
    Route::put('employees/{id}', [E::class, 'update'])->middleware($hr);
    Route::patch('employees/{id}/status', [E::class, 'updateStatus'])->middleware($hr);
    Route::post('employees/{id}/credentials/reset', [E::class, 'resetCredentials'])->middleware($hr);
    Route::get('employees/{id}/login-info', [E::class, 'loginInfo'])->middleware($hr);
    Route::patch('employees/{id}/username', [E::class, 'changeUsername'])->middleware($hr);
    Route::post('employees/{id}/account/lock', [E::class, 'lock'])->middleware($hr);
    Route::post('employees/{id}/account/unlock', [E::class, 'unlock'])->middleware($hr);
    Route::delete('employees/{id}', [E::class, 'destroy'])->middleware($hr);

    Route::get('me/profile', [E::class, 'myProfile']);
    Route::put('me/profile', [E::class, 'updateMyProfile']);
    Route::get('me/salary-tracker', [E::class, 'mySalaryTracker']);

    Route::get('employees/{id}/payroll-config', [E::class, 'getPayrollConfig'])->middleware($self);
    Route::put('employees/{id}/payroll-config', [E::class, 'upsertPayrollConfig'])->middleware($hr);
    Route::post('employees/{id}/payroll-config/preview', [E::class, 'previewPayrollConfig'])->middleware($hr);
    Route::get('employees/{id}/payroll-history', [E::class, 'payrollHistory'])->middleware($self);
    Route::get('employees/{id}/salary-tracker', [E::class, 'salaryTracker'])->middleware($self);
});
