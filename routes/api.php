<?php

declare(strict_types=1);

use App\Http\Controllers\MeasurementPhotoController;
use App\Http\Controllers\MoolreWebhookController;
use App\Http\Controllers\PaystackWebhookController;
use App\Http\Controllers\SystemMaintenanceController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Controllers\WhatsappWebhookController;
use App\Http\Middleware\LogWebhookThrottleTrips;
use Illuminate\Support\Facades\Route;

// Throttle: 60 events per minute per client IP is a generous gateway-
// re-delivery budget. Without this the webhook controllers - which DB-
// touch and call back out to the gateway on each event - turn into a
// free DoS amplifier the moment a webhook URL leaks (audit BE-H2).
// LogWebhookThrottleTrips wraps the throttle so 429s escalate to log /
// Sentry - we want to know whether it's an attack or a retry storm
// (audit BE-NIDLO-PAY-WH-05).
Route::post('/webhooks/moolre', MoolreWebhookController::class)
    ->middleware([LogWebhookThrottleTrips::class, 'throttle:60,1'])
    ->name('webhooks.moolre');

Route::post('/webhooks/paystack', PaystackWebhookController::class)
    ->middleware([LogWebhookThrottleTrips::class, 'throttle:60,1'])
    ->name('webhooks.paystack');

Route::post('/webhooks/telegram', TelegramWebhookController::class)
    ->middleware([LogWebhookThrottleTrips::class, 'throttle:120,1'])
    ->name('webhooks.telegram');

Route::get('/webhooks/whatsapp', [WhatsappWebhookController::class, 'verify'])
    ->middleware([LogWebhookThrottleTrips::class, 'throttle:300,1'])
    ->name('webhooks.whatsapp.verify');

Route::post('/webhooks/whatsapp', [WhatsappWebhookController::class, 'receive'])
    ->middleware([LogWebhookThrottleTrips::class, 'throttle:300,1'])
    ->name('webhooks.whatsapp');

// QA-AD-OPS-011 - Public maintenance-flag read. Unauthenticated by
// design - the PWA needs to read this BEFORE login (e.g. to render the
// banner on the auth screens). Throttled at 120/min/IP to defend against
// a polling-loop bug in any one client without burdening the legitimate
// heartbeat (which we expect to be roughly 1/30s per active tab).
Route::get('/system/maintenance', SystemMaintenanceController::class)
    ->middleware('throttle:120,1')
    ->name('system.maintenance');

// Local-disk measurement photos are served behind a signed Sanctum-authed
// route - body scans are sensitive PII so the URL expires per
// `config/measurements.php` and the controller verifies ownership before
// streaming. ImageKit / Backblaze go direct via the resolver and never
// hit this route.
Route::middleware(['auth:sanctum', 'signed'])
    ->get('/measurements/{measurement}/photo', MeasurementPhotoController::class)
    ->name('measurements.photo');
