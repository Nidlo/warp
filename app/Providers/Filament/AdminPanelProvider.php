<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\EnableTwoFactor;
use App\Filament\Pages\Auth\TwoFactorAwareLogin;
use App\Filament\Widgets\ActiveUsersWidget;
use App\Filament\Widgets\BetaCohortWidget;
use App\Filament\Widgets\FraudSignalsWidget;
use App\Filament\Widgets\MyRecentActionsWidget;
use App\Filament\Widgets\OrdersByStatusWidget;
use App\Filament\Widgets\OrphanRetentionWidget;
use App\Filament\Widgets\PayoutsHealthWidget;
use App\Filament\Widgets\RevenueWidget;
use App\Filament\Widgets\ScheduleMonitorWidget;
use App\Filament\Widgets\SystemHealthWidget;
use App\Filament\Widgets\VerificationQueueWidget;
use App\Http\Middleware\AdminSecurityHeaders;
use App\Http\Middleware\ForceAdminReauth;
use App\Http\Middleware\GracefulPanelAuthenticate;
use App\Http\Middleware\RedirectImpersonatedFromAdmin;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\MenuItem;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\MaxWidth;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('admin')
            ->path('admin')
            // QA-AD-AUTH-004 / QA-AD-AUTH-006: Custom Login subclass adds a
            // TOTP / recovery-code challenge after a successful password
            // verification when the admin has 2FA enabled. Falls through to
            // standard Filament login (email + password + remember, no
            // magic-link variant) for admins without 2FA - so the AUTH-006
            // constraint still holds.
            ->login(TwoFactorAwareLogin::class)
            // QA-AD-AUTH-009: Filament's stock RequestPasswordReset +
            // ResetPassword pages at /admin/password-reset/{request,reset}.
            // Audit logging is handled by LogAdminPasswordResetEvents
            // listener (no page subclassing needed - the framework events
            // PasswordResetLinkSent + PasswordReset are the cleaner hook).
            ->passwordReset()
            ->brandName('Nidlo Admin')
            // QA-AD-PHASE0-006: list-heavy admin views (Users, Orders,
            // Payments, AuditLog) need the full viewport.
            ->maxContentWidth(MaxWidth::Full)
            ->colors([
                'primary' => Color::Indigo,
            ])
            // QA-AD-AUTH-007: admin profile-menu action that revokes all
            // OTHER sessions / Sanctum tokens, leaving the current one intact.
            ->userMenuItems([
                // QA-AD-AUTH-004 / QA-AD-AUTH-010: profile-menu link to TOTP
                // enrollment + recovery-code regeneration. Visible to every
                // admin (super-admin + finance MUST enroll; support +
                // moderator are recommended only).
                MenuItem::make()
                    ->label('Two-factor authentication')
                    ->icon('heroicon-o-shield-check')
                    ->url(fn (): string => EnableTwoFactor::getUrl())
                    ->sort(40),
                MenuItem::make()
                    ->label('Logout other devices')
                    ->icon('heroicon-o-shield-exclamation')
                    ->postAction(fn (): string => route('admin.logout-other-devices'))
                    ->sort(50),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Pages\Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                SystemHealthWidget::class,
                ActiveUsersWidget::class,
                BetaCohortWidget::class,
                RevenueWidget::class,
                PayoutsHealthWidget::class,
                VerificationQueueWidget::class,
                OrphanRetentionWidget::class,
                OrdersByStatusWidget::class,
                MyRecentActionsWidget::class,
                ScheduleMonitorWidget::class,
                FraudSignalsWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                // QA-AD-OPS-008: defense-in-depth security headers
                AdminSecurityHeaders::class,
                // QA-AD-USER-012: catch impersonated sessions on /admin/*
                // BEFORE Filament's Authenticate fires its 403 (the target
                // user has no admin role). Single-click recovery to the
                // impersonation-stop endpoint instead of a dead 403 page.
                RedirectImpersonatedFromAdmin::class,
                // QA-AD-OPS-003: 60/min/IP throttle (rate limiter defined in
                // AppServiceProvider boot; login throttle is separate and
                // built-in via Filament's Login::authenticate -> rateLimit(5))
                'throttle:admin-panel',
            ])
            ->renderHook(
                PanelsRenderHook::BODY_START,
                // QA-AD-AUTH-004 (rev) - soft banner shown only when the
                // current admin has NO second factor enabled. Pre-check
                // auth state in the closure so a banner that isn't going
                // to show doesn't even compile a view (and so the closure
                // doesn't touch session / Blade::render on EVERY panel
                // response in a way that confused CSRF earlier).
                function (): string {
                    $admin = auth()->user();
                    if (! ($admin instanceof \App\Models\User)) {
                        return '';
                    }
                    if ($admin->hasAnyAdminSecondFactor()) {
                        return '';
                    }

                    return view('filament.partials.second-factor-banner')->render();
                },
            )
            ->authMiddleware([
                // Drop-in replacement for Filament\Http\Middleware\Authenticate.
                // Identical behavior EXCEPT the "authenticated but
                // !canAccessPanel" case: stock Filament aborts 403 (a dead
                // end a stale cross-env session can only escape via a manual
                // cookie wipe); this subclass logs the user out and bounces
                // them to login instead. Authorization is unchanged - a
                // non-admin is still denied, the FAILURE UX is just not a
                // trap. Subclassing (not a sibling middleware) is required
                // because Laravel middleware priority hoists the auth
                // middleware ahead of any "run before it" sibling.
                GracefulPanelAuthenticate::class,
                // QA-AD-AUTH-004 (rev): the old EnforceTwoFactor middleware
                // hard-bounced super-admin/finance to /admin/profile/2fa
                // until they enrolled. The policy is now soft - admin
                // chooses TOTP / Email OTP / SMS OTP at login (cascade
                // priority). Banner via renderHook below nudges those
                // with zero methods, but never blocks the panel.
                // QA-AD-AUTH-008: 30-min idle timeout, admin-panel-only.
                ForceAdminReauth::class,
            ]);
    }
}
