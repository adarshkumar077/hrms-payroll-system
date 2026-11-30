<?php

use App\Http\Controllers\Api\V1\HealthController;
use Illuminate\Support\Facades\Route;

/*
| All routes here are served under /api/v1 (bootstrap/app.php apiPrefix).
| Mirror the Nest controllers 1:1 (same path, verb, JSON). Public routes need no middleware;
| authenticated ones go in a Route::middleware('auth.jwt') group once the auth port lands.
*/

Route::get('health', [HealthController::class, 'check']);

// One file per module (routes/api/<module>.php) so parallel ports never edit the same file.
// Inside a module file: Route::middleware('auth.jwt')->group(...) and ->middleware('roles:HR,ADMIN').
foreach (glob(__DIR__.'/api/*.php') ?: [] as $moduleRoutes) {
    require $moduleRoutes;
}
