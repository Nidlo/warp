<?php

declare(strict_types=1);

namespace App\Filament\Resources\CountryResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\CountryResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class ListCountries extends ListRecords
{
    use LogsAdminActions;

    protected static string $resource = CountryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            Action::make('flush_phone_validation_cache')
                ->label('Bust phone-validation cache')
                ->icon('heroicon-o-arrow-path')
                ->color('warning')
                ->visible(fn (): bool => Auth::user()?->can('flushPhoneCache', \App\Models\Country::class) === true)
                ->requiresConfirmation()
                ->modalHeading('Flush PhoneValidationService cache')
                ->modalDescription('PhoneValidationService caches active_countries for 5 minutes. Bust the cache after toggling is_active so the next validation request re-reads from the DB.')
                ->action(function (): void {
                    try {
                        // Same key used by PhoneValidationService::activeCountries()
                        Cache::forget('active_countries');

                        $this->logAdminAction('country.phone_cache_flushed', null, [
                            'cache_key' => 'active_countries',
                        ]);

                        FilamentNotification::make()
                            ->title('Phone-validation cache flushed')
                            ->body('Next phone-validation request will re-read active countries from the DB.')
                            ->success()
                            ->send();
                    } catch (Throwable $e) {
                        Log::error('Phone-validation cache flush failed', [
                            'actor_id' => Auth::id(),
                            'exception' => $e->getMessage(),
                        ]);

                        FilamentNotification::make()
                            ->title('Could not flush cache')
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }
}
