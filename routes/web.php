<?php

use App\Http\Controllers\Admin\ImpersonationController;
use App\Http\Controllers\Admin\LogoutOtherDevicesController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\Notifications\DeepLinkController;
use App\Http\Controllers\Notifications\UnsubscribeController;
use App\Http\Middleware\RestrictAdminIps;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', function () {
    return view('welcome');
});

// Health probe - strip session/cookie middleware so LB probes don't
// allocate session rows or hand out XSRF cookies on every poll.
Route::get('/up', HealthController::class)
    ->name('health')
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        VerifyCsrfToken::class,
    ]);

// QA-AD-OPS-006 - Deep health probe for the admin/ops monitors. Same
// stripped middleware so external pollers don't allocate sessions.
Route::get('/admin/health', [HealthController::class, 'deep'])
    ->name('admin.health')
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        VerifyCsrfToken::class,
    ]);

// Admin-only routes outside the Filament panel: admin guard and session,
// same address allowlist as the panel.
Route::middleware(['web', RestrictAdminIps::class, 'auth:admin'])->group(function () {
    Route::post('/admin/security/logout-other-devices', LogoutOtherDevicesController::class)
        ->name('admin.logout-other-devices');

    Route::post('/admin/impersonate/{user}', [ImpersonationController::class, 'start'])
        ->name('admin.impersonate.start');

    Route::get('/admin/verification-documents/{document}/file', \App\Http\Controllers\VerificationDocumentFileController::class)
        ->middleware('signed')
        ->name('admin.verification-documents.file');
});

// Impersonation runs in the app's session, never the admin's: the admin
// opens a single-use signed link here, and Stop ends only this session.
Route::get('/impersonation/enter/{token}', [ImpersonationController::class, 'enter'])
    ->middleware(['web', 'signed'])
    ->name('impersonation.enter');

Route::match(['get', 'post'], '/impersonation/stop', [ImpersonationController::class, 'stop'])
    ->middleware(['web', 'auth'])
    ->name('impersonation.stop');

// Unsubscribe link stamped into every notification email and its
// List-Unsubscribe header. Signed, so it works without a session. GET only
// shows a confirm page, because mail scanners open links; POST applies it,
// both from that page and from RFC 8058 one-click (CSRF-exempt, the
// signature is the guard).
Route::get('/notifications/unsubscribe/{user}', [UnsubscribeController::class, 'show'])
    ->middleware(['web', 'signed', 'throttle:30,1'])
    ->name('notifications.unsubscribe');
Route::post('/notifications/unsubscribe/{user}', [UnsubscribeController::class, 'store'])
    ->middleware(['web', 'signed', 'throttle:30,1'])
    ->name('notifications.unsubscribe.store');

// Short link at the end of every notification SMS, to the settings page.
Route::get('/p', fn () => redirect()->away(rtrim((string) config('app.frontend_url'), '/').'/notifications/preferences'))
    ->middleware('throttle:60,1')
    ->name('notifications.preferences-link');

Route::get('/n/{notification}', DeepLinkController::class)
    ->middleware(['web', 'throttle:60,1'])
    ->name('notifications.deep-link');

// Identity documents are private: a signed, short-lived URL, and the
// controller allows only the owner or a verification reviewer.
Route::get('/verification-documents/{document}/file', \App\Http\Controllers\VerificationDocumentFileController::class)
    ->middleware(['web', 'auth', 'signed'])
    ->name('verification-documents.file');
