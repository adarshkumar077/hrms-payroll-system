<?php

use App\Http\Controllers\InstallController;
use Illuminate\Support\Facades\Route;

// One-time installer for hosts without SSH. The controller answers 404 unless INSTALL_TOKEN is set
// and storage/app/installed.lock is absent. No session/CSRF middleware: the token is the credential.
Route::get('install', [InstallController::class, 'show']);
Route::post('install', [InstallController::class, 'run']);
