<?php

use App\Http\Controllers\Api\V1\ShiftsController;
use Illuminate\Support\Facades\Route;

// Port of apps/api/src/shifts/shifts.controller.ts
Route::middleware('auth.jwt')->group(function () {
    Route::get('shifts', [ShiftsController::class, 'index'])->middleware('roles:SUPER_ADMIN,HR,ADMIN');
    Route::post('shifts/seed-defaults', [ShiftsController::class, 'seedDefaults'])->middleware('roles:SUPER_ADMIN,HR');
    Route::post('shifts', [ShiftsController::class, 'store'])->middleware('roles:SUPER_ADMIN,HR');
    Route::get('shifts/roster', [ShiftsController::class, 'roster'])->middleware('roles:SUPER_ADMIN,HR,ADMIN');
    Route::put('shifts/{id}', [ShiftsController::class, 'update'])->middleware('roles:SUPER_ADMIN,HR');
    Route::post('shifts/assign', [ShiftsController::class, 'assign'])->middleware('roles:SUPER_ADMIN,HR');
    Route::post('shifts/assign/bulk', [ShiftsController::class, 'bulk'])->middleware('roles:SUPER_ADMIN,HR');
    Route::get('me/shift', [ShiftsController::class, 'myShift']);
    Route::post('me/shift-change', [ShiftsController::class, 'requestChange']);
    Route::get('shift-changes', [ShiftsController::class, 'listChanges'])->middleware('roles:SUPER_ADMIN,HR,ADMIN');
    Route::post('shift-changes/{id}/review', [ShiftsController::class, 'review'])->middleware('roles:SUPER_ADMIN,HR,ADMIN');
});
