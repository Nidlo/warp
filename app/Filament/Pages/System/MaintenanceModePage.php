<?php

declare(strict_types=1);

namespace App\Filament\Pages\System;

use App\Services\MaintenanceModeService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * AD-NIDLO-DEPLOY-01 / QA-AD-OPS-011 — Super-admin toggle for the
 * client-facing maintenance flag. Stays inside the admin panel even
 * when active (the flag does NOT 503 the panel; it's read-only by the
 * PWA via /api/system/maintenance), so the operator can flip it back
 * off from the same page.
 */
class MaintenanceModePage extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-wrench-screwdriver';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?string $navigationLabel = 'Maintenance mode';

    protected static ?int $navigationSort = 20;

    protected static string $view = 'filament.pages.system.maintenance-mode';

    protected static ?string $slug = 'system/maintenance-mode';

    public static function canAccess(): bool
    {
        return Auth::user()?->hasRole('super-admin') === true;
    }

    /**
     * @return array{active: bool, message: string|null, since: string|null}
     */
    public function getStatus(): array
    {
        return app(MaintenanceModeService::class)->status();
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->enableAction(),
            $this->disableAction(),
        ];
    }

    private function enableAction(): Action
    {
        return Action::make('enable_maintenance')
            ->label('Enable maintenance mode')
            ->icon('heroicon-o-exclamation-triangle')
            ->color('warning')
            ->visible(fn (): bool => ! app(MaintenanceModeService::class)->isActive())
            ->requiresConfirmation()
            ->modalHeading('Enable client maintenance mode')
            ->modalDescription('The PWA will display the banner across all tabs the moment its next /api/system/maintenance poll fires (~30 seconds). The admin panel is NOT affected — flip the flag back off from this page when you\'re done.')
            ->form([
                Textarea::make('message')
                    ->label('Banner message (optional)')
                    ->placeholder('Brief deploy in progress — back in ~5 minutes.')
                    ->maxLength(500),
            ])
            ->action(function (array $data): void {
                try {
                    app(MaintenanceModeService::class)->enable($data['message'] ?? null);

                    Notification::make()
                        ->title('Maintenance mode enabled')
                        ->body('PWA clients will see the banner on their next poll.')
                        ->success()
                        ->send();
                } catch (Throwable $e) {
                    Log::error('Enable maintenance failed', ['exception' => $e->getMessage()]);
                    Notification::make()->title('Could not enable maintenance')->danger()->send();
                }
            });
    }

    private function disableAction(): Action
    {
        return Action::make('disable_maintenance')
            ->label('Disable maintenance mode')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->visible(fn (): bool => app(MaintenanceModeService::class)->isActive())
            ->requiresConfirmation()
            ->modalHeading('Disable client maintenance mode')
            ->modalDescription('PWA banner clears on the next /api/system/maintenance poll. Audit-logged.')
            ->action(function (): void {
                try {
                    app(MaintenanceModeService::class)->disable();
                    Notification::make()->title('Maintenance mode disabled')->success()->send();
                } catch (Throwable $e) {
                    Log::error('Disable maintenance failed', ['exception' => $e->getMessage()]);
                    Notification::make()->title('Could not disable maintenance')->danger()->send();
                }
            });
    }
}
