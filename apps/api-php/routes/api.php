<?php

use App\Http\Controllers\Api\V1\HealthController;
use Illuminate\Support\Facades\Route;

/*
| All routes here are served under /api/v1 (bootstrap/app.php apiPrefix).
| Mirror the Nest controllers 1:1 (same path, verb, JSON). Public routes need no middleware;
| authenticated ones go in a Route::middleware('auth.jwt') group once the auth port lands.
*/

Route::get('health', [HealthController::class, 'check']);
