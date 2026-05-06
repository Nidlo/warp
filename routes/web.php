<?php

use App\Http\Controllers\Admin\ImpersonationController;
use App\Http\Controllers\Admin\LogoutOtherDevicesController;
use App\Http\Controllers\HealthController;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

Route::get('/', function () {
    return view('welcome');
});

// Health probe — strip session/cookie middleware so LB probes don't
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

// QA-AD-OPS-006 — Deep health probe for the admin/ops monitors. Same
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

// QA-AD-AUTH-007 — Revoke OTHER admin sessions + Sanctum tokens. Routed via
// the standard web stack so the admin's session cookie + CSRF token are
// available. The controller checks Auth::user() itself and redirects to
// /admin/login when absent — avoids needing a `login` named-route binding
// (Filament uses `filament.admin.auth.login` not `login`).
Route::post('/admin/security/logout-other-devices', LogoutOtherDevicesController::class)
    ->middleware(['web'])
    ->name('admin.logout-other-devices');

// QA-AD-USER-012 — Audit-logged user impersonation. Start is super-admin
// only (controller-enforced); stop is reachable from the impersonated user
// session itself, so it must be 'web' but not 'auth' (the impersonated
// user IS authenticated; gating on canImpersonate would lock them out).
Route::post('/admin/impersonate/{user}', [ImpersonationController::class, 'start'])
    ->middleware(['web', 'auth'])
    ->name('admin.impersonate.start');

Route::match(['get', 'post'], '/admin/impersonate-stop', [ImpersonationController::class, 'stop'])
    ->middleware(['web', 'auth'])
    ->name('admin.impersonate.stop');
