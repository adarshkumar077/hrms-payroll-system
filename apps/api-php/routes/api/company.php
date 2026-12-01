<?php

use App\Http\Controllers\Api\V1\CompanyController;
use Illuminate\Support\Facades\Route;

// Port of apps/api/src/company/company.controller.ts
Route::middleware('auth.jwt')->prefix('company')->group(function () {
    Route::get('/', [CompanyController::class, 'show'])->middleware('roles:SUPER_ADMIN,HR,ADMIN');
    Route::get('details', [CompanyController::class, 'details']);
    Route::put('/', [CompanyController::class, 'update'])->middleware('roles:SUPER_ADMIN,HR');
    Route::put('logo', [CompanyController::class, 'updateLogo'])->middleware('roles:SUPER_ADMIN,HR');
    Route::get('settings', [CompanyController::class, 'settings'])->middleware('roles:SUPER_ADMIN,HR');
    Route::get('settings/public', [CompanyController::class, 'publicSettings']);
    Route::put('settings', [CompanyController::class, 'updateSettingsBulk'])->middleware('roles:SUPER_ADMIN,HR');
    Route::put('settings/{key}', [CompanyController::class, 'upsertSetting'])->middleware('roles:SUPER_ADMIN,HR');
    Route::get('policies', [CompanyController::class, 'policies']);
    Route::put('policies/{code}', [CompanyController::class, 'updatePolicy'])->middleware('roles:SUPER_ADMIN,HR');
});
