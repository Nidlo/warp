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

// QA-BE-NOTIF-009 / BE-NIDLO-NOTIF-08 - One-click unsubscribe link
// stamped into every transactional email's footer + List-Unsubscribe
// header. URL is signed via URL::signedRoute so the route doesn't need
// auth (the recipient isn't logged into the panel when reading their
// inbox). Both GET and POST accepted: GET for the in-email link, POST
// for RFC 8058 List-Unsubscribe-Post=One-Click that Gmail/Outlook fire.
Route::match(['get', 'post'], '/notifications/unsubscribe/{user}', UnsubscribeController::class)
    ->middleware(['web', 'signed'])
    ->name('notifications.unsubscribe');

Route::get('/n/{notification}', DeepLinkController::class)
    ->middleware(['web', 'throttle:60,1'])
    ->name('notifications.deep-link');

// Identity documents are private: a signed, short-lived URL, and the
// controller allows only the owner or a verification reviewer.
Route::get('/verification-documents/{document}/file', \App\Http\Controllers\VerificationDocumentFileController::class)
    ->middleware(['web', 'auth', 'signed'])
    ->name('verification-documents.file');
