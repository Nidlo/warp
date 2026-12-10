<?php

declare(strict_types=1);

namespace App\Filament\Resources\SpecializationResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\SpecializationResource;
use App\Jobs\MergeSpecializationsJob;
use App\Models\Specialization;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class ListSpecializations extends ListRecords
{
    use LogsAdminActions;

    protected static string $resource = SpecializationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            $this->mergeSpecializationAction(),
        ];
    }

    private function mergeSpecializationAction(): Action
    {
        return Action::make('merge_specialization')
            ->label('Merge specialization')
            ->icon('heroicon-o-arrows-pointing-in')
            ->color('warning')
            ->visible(fn (): bool => Auth::user()?->hasRole('super-admin') === true)
            ->requiresConfirmation()
            ->modalHeading('Merge two specializations')
            ->modalDescription('Rewrites every designer_profiles.specializations JSONB array (replaces loser name with winner name + dedupes), then hard-deletes the loser. Irreversible from the panel - restore via DB backup if needed.')
            ->form([
                Select::make('winner_id')
                    ->label('Winner (kept)')
                    ->options(fn (): array => Specialization::query()->orderBy('name')->pluck('name', 'id')->toArray())
                    ->required()
                    ->searchable(),
                Select::make('loser_id')
                    ->label('Loser (deleted, name replaced)')
                    ->options(fn (): array => Specialization::query()->orderBy('name')->pluck('name', 'id')->toArray())
                    ->required()
                    ->searchable(),
            ])
            ->action(function (array $data): void {
                $winnerId = (string) $data['winner_id'];
                $loserId = (string) $data['loser_id'];

                if ($winnerId === $loserId) {
                    FilamentNotification::make()
                        ->title('Winner and loser cannot be the same specialization')
                        ->danger()
                        ->send();

                    return;
                }

                try {
                    MergeSpecializationsJob::dispatch($winnerId, $loserId, (string) Auth::id());

                    $this->logAdminAction('specialization.merge_dispatched', null, [
                        'winner_id' => $winnerId,
                        'loser_id' => $loserId,
                    ]);

                    FilamentNotification::make()
                        ->title('Merge job dispatched')
                        ->body('Designer profiles will be rewritten in the background.')
                        ->success()
                        ->send();
                } catch (Throwable $e) {
                    Log::error('Merge specialization dispatch failed', [
                        'winner_id' => $winnerId,
                        'loser_id' => $loserId,
                        'exception' => $e->getMessage(),
                    ]);
                    FilamentNotification::make()
                        ->title('Could not dispatch merge job')
                        ->danger()
                        ->send();
                }
            });
    }
}
