<?php

use App\Http\Controllers\Api\V1\HolidaysController;
use Illuminate\Support\Facades\Route;

// Port of apps/api/src/holidays/holidays.controller.ts
Route::middleware('auth.jwt')->group(function () {
    Route::get('holidays', [HolidaysController::class, 'index'])->middleware('roles:SUPER_ADMIN,HR,ADMIN');
    Route::post('holidays', [HolidaysController::class, 'store'])->middleware('roles:SUPER_ADMIN,HR,ADMIN');
    Route::post('holidays/quick', [HolidaysController::class, 'quick'])->middleware('roles:SUPER_ADMIN,HR,ADMIN');
    Route::post('holidays/import', [HolidaysController::class, 'import'])->middleware('roles:SUPER_ADMIN,HR,ADMIN');
    Route::get('holidays/audit', [HolidaysController::class, 'audit'])->middleware('roles:SUPER_ADMIN');
    Route::put('holidays/{id}', [HolidaysController::class, 'update'])->middleware('roles:SUPER_ADMIN,HR,ADMIN');
    Route::delete('holidays/{id}', [HolidaysController::class, 'destroy'])->middleware('roles:SUPER_ADMIN,HR,ADMIN');
    Route::get('me/holidays', [HolidaysController::class, 'myCalendar']);
    Route::get('employees/{employeeId}/holidays', [HolidaysController::class, 'employeeCalendar'])->middleware('roles:SUPER_ADMIN,HR,ADMIN');
});
