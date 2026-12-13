<?php

declare(strict_types=1);

use App\Http\Controllers\Testing\TestingAuthController;
use App\Http\Controllers\Testing\TestingNotificationController;
use App\Http\Controllers\Testing\TestingWebhookController;
use App\Http\Middleware\EnsureTestingEnvironment;
use Illuminate\Support\Facades\Route;

/*
| E2e helper routes. Registered from bootstrap/app.php only when APP_ENV is
| testing, and guarded again by EnsureTestingEnvironment.
*/
Route::prefix('__testing')
    ->middleware(['web', EnsureTestingEnvironment::class, 'throttle:120,1'])
    ->group(function (): void {
        Route::post('login', [TestingAuthController::class, 'login']);
        Route::post('designer-invite', [TestingAuthController::class, 'designerInvite']);
        Route::post('reset', [TestingAuthController::class, 'reset']);
        Route::post('telegram', [TestingWebhookController::class, 'telegram']);
        Route::post('whatsapp', [TestingWebhookController::class, 'whatsapp']);
        Route::post('notify', [TestingNotificationController::class, 'notify']);
    });
