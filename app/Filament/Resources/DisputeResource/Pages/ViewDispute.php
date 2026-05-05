<?php

declare(strict_types=1);

namespace App\Filament\Resources\DisputeResource\Pages;

use App\Enums\DisputeResolution;
use App\Filament\Resources\DisputeResource;
use App\Models\Dispute;
use App\Services\Dispute\DisputeService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class ViewDispute extends ViewRecord
{
    protected static string $resource = DisputeResource::class;

    protected function getHeaderActions(): array
    {
        /** @var Dispute $dispute */
        $dispute = $this->getRecord();

        return [
            $this->assignToSelfAction($dispute),
            $this->resolveAction($dispute),
            $this->closeAction($dispute),
        ];
    }

    private function assignToSelfAction(Dispute $dispute): Action
    {
        return Action::make('assign_to_self')
            ->label('Assign to me')
            ->icon('heroicon-o-user-plus')
            ->color('info')
            ->visible(fn (): bool => ($dispute->isOpen() || $dispute->isInvestigating())
                && Auth::user()?->can('assignTo', $dispute) === true)
            ->requiresConfirmation()
            ->action(function () use ($dispute): void {
                try {
                    app(DisputeService::class)->assignTo($dispute, Auth::user());

                    FilamentNotification::make()
                        ->title('Dispute assigned')
                        ->success()
                        ->send();
                } catch (Throwable $e) {
                    Log::error('Dispute assign failed', ['exception' => $e->getMessage()]);
                    FilamentNotification::make()
                        ->title('Could not assign')
                        ->danger()
                        ->send();
                }
            });
    }

    private function resolveAction(Dispute $dispute): Action
    {
        return Action::make('resolve')
            ->label('Resolve')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->visible(fn (): bool => ! $dispute->isResolved()
                && ! $dispute->isClosed()
                && Auth::user()?->can('resolve', $dispute) === true)
            ->requiresConfirmation()
            ->modalDescription('Resolution=Refund/PartialRefund triggers refund + designer-wallet clawback. Notifications fire to both parties.')
            ->form([
                Select::make('resolution')
                    ->options(collect(DisputeResolution::cases())->mapWithKeys(fn (DisputeResolution $r) => [$r->value => ucwords(str_replace('_', ' ', $r->value))])->toArray())
                    ->required(),
                TextInput::make('amount')
                    ->label('Amount (pesewas; only for Partial refund)')
                    ->numeric()
                    ->minValue(0),
                Textarea::make('notes')
                    ->label('Resolution notes')
                    ->required()
                    ->minLength(10)
                    ->maxLength(2000),
            ])
            ->action(function (array $data) use ($dispute): void {
                try {
                    app(DisputeService::class)->resolve(
                        $dispute,
                        Auth::user(),
                        DisputeResolution::from($data['resolution']),
                        isset($data['amount']) && $data['amount'] !== '' ? (int) $data['amount'] : null,
                        (string) $data['notes'],
                    );

                    FilamentNotification::make()
                        ->title('Dispute resolved')
                        ->body('Both parties notified.')
                        ->success()
                        ->send();
                } catch (Throwable $e) {
                    Log::error('Dispute resolve failed', ['dispute_id' => $dispute->id, 'exception' => $e->getMessage()]);
                    FilamentNotification::make()
                        ->title('Could not resolve dispute')
                        ->body('No changes saved (transaction rolled back).')
                        ->danger()
                        ->send();
                }
            });
    }

    private function closeAction(Dispute $dispute): Action
    {
        return Action::make('close')
            ->label('Close')
            ->icon('heroicon-o-no-symbol')
            ->color('gray')
            ->visible(fn (): bool => $dispute->isResolved()
                && Auth::user()?->can('close', $dispute) === true)
            ->requiresConfirmation()
            ->action(function () use ($dispute): void {
                try {
                    app(DisputeService::class)->close($dispute, Auth::user());

                    FilamentNotification::make()
                        ->title('Dispute closed')
                        ->success()
                        ->send();
                } catch (Throwable $e) {
                    Log::error('Dispute close failed', ['exception' => $e->getMessage()]);
                    FilamentNotification::make()
                        ->title('Could not close')
                        ->danger()
                        ->send();
                }
            });
    }
}
