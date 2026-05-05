<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\Widgets\ActiveUsersWidget;
use App\Filament\Widgets\BetaCohortWidget;
use App\Filament\Widgets\FraudSignalsWidget;
use App\Filament\Widgets\MyRecentActionsWidget;
use App\Filament\Widgets\OrdersByStatusWidget;
use App\Filament\Widgets\PayoutsHealthWidget;
use App\Filament\Widgets\RevenueWidget;
use App\Filament\Widgets\ScheduleMonitorWidget;
use App\Filament\Widgets\SystemHealthWidget;
use App\Filament\Widgets\VerificationQueueWidget;
use App\Http\Middleware\AdminSecurityHeaders;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\MenuItem;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\MaxWidth;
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
            // QA-AD-AUTH-006: Filament 3's stock Login page exposes only
            // email + password + remember — no magic-link variant — so this
            // single ->login() call satisfies "magic-link disabled" by
            // default. Don't swap in a custom Login class without re-checking.
            ->login()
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
                // QA-AD-OPS-003: 60/min/IP throttle (rate limiter defined in
                // AppServiceProvider boot; login throttle is separate and
                // built-in via Filament's Login::authenticate -> rateLimit(5))
                'throttle:admin-panel',
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
