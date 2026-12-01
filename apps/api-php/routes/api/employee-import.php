<?php

use App\Http\Controllers\Api\V1\EmployeeImportController;
use Illuminate\Support\Facades\Route;

// Port of apps/api/src/employee-import/employee-import.controller.ts
Route::middleware('auth.jwt')->prefix('employee-import')->group(function () {
    Route::get('template', [EmployeeImportController::class, 'template'])->middleware('roles:SUPER_ADMIN,ADMIN,HR');
    Route::post('preview', [EmployeeImportController::class, 'preview'])->middleware('roles:SUPER_ADMIN,ADMIN,HR');
    Route::post('commit', [EmployeeImportController::class, 'commit'])->middleware('roles:SUPER_ADMIN');
    Route::get('jobs', [EmployeeImportController::class, 'jobs'])->middleware('roles:SUPER_ADMIN,ADMIN,HR');
});
