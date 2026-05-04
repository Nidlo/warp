<?php

declare(strict_types=1);

use App\Http\Controllers\MoolreWebhookController;
use App\Http\Controllers\PaystackWebhookController;
use App\Http\Middleware\LogWebhookThrottleTrips;
use Illuminate\Support\Facades\Route;

// Throttle: 60 events per minute per client IP is a generous gateway-
// re-delivery budget. Without this the webhook controllers — which DB-
// touch and call back out to the gateway on each event — turn into a
// free DoS amplifier the moment a webhook URL leaks (audit BE-H2).
// LogWebhookThrottleTrips wraps the throttle so 429s escalate to log /
// Sentry — we want to know whether it's an attack or a retry storm
// (audit BE-NIDLO-PAY-WH-05).
Route::post('/webhooks/moolre', MoolreWebhookController::class)
    ->middleware([LogWebhookThrottleTrips::class, 'throttle:60,1'])
    ->name('webhooks.moolre');

Route::post('/webhooks/paystack', PaystackWebhookController::class)
    ->middleware([LogWebhookThrottleTrips::class, 'throttle:60,1'])
    ->name('webhooks.paystack');
