<?php

declare(strict_types=1);

use App\Http\Controllers\MoolreWebhookController;
use App\Http\Controllers\PaystackWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/moolre', MoolreWebhookController::class)
    ->name('webhooks.moolre');

Route::post('/webhooks/paystack', PaystackWebhookController::class)
    ->name('webhooks.paystack');
