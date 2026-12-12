<?php

use App\Http\Controllers\HealthController;
use App\Http\Controllers\PublicSite\ContactSubmissionController;
use App\Http\Controllers\SmsWebhookController;
use App\Http\Controllers\Tenant\EtimsCallbackController;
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

Route::post('/digitax/callback/{token}', EtimsCallbackController::class)
    ->where('token', '[a-f0-9]{48}')
    ->middleware(['platform.https', 'throttle:120,1'])
    ->name('digitax.callback');

Route::post('/sms/webhooks/status', [SmsWebhookController::class, 'status'])
    ->middleware('throttle:120,1')->name('sms.webhook.status');
Route::post('/sms/webhooks/inbound', [SmsWebhookController::class, 'inbound'])
    ->middleware('throttle:120,1')->name('sms.webhook.inbound');
