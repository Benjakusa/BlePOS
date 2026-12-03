<?php

use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

Route::get('/health/live', [HealthController::class, 'live'])
    ->withoutMiddleware('throttle:api')
    ->name('health.live');
Route::get('/health/ready', [HealthController::class, 'ready'])
    ->withoutMiddleware('throttle:api')
    ->name('health.ready');
