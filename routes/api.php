<?php

use App\Http\Controllers\HealthController;
use App\Http\Controllers\PublicSite\ContactSubmissionController;
use Illuminate\Support\Facades\Route;

Route::get('/health/live', [HealthController::class, 'live'])
    ->withoutMiddleware('throttle:api')
    ->name('health.live');
Route::get('/health/ready', [HealthController::class, 'ready'])
    ->withoutMiddleware('throttle:api')
    ->name('health.ready');
Route::post('/public/contact', [ContactSubmissionController::class, 'store'])
    ->middleware('throttle:5,1')
    ->name('public.contact.submit');
