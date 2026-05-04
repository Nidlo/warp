<?php

declare(strict_types=1);

namespace App\Filament\Resources\WalletAccountResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\WalletAccountResource;
use App\Models\WalletAccount;
use App\Services\Wallet\WalletService;
use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class ViewWalletAccount extends ViewRecord
{
    use LogsAdminActions;

    protected static string $resource = WalletAccountResource::class;

    protected function getHeaderActions(): array
    {
        /** @var WalletAccount $wallet */
        $wallet = $this->getRecord();

        return [
            $this->reresolveAction($wallet),
        ];
    }

    private function reresolveAction(WalletAccount $wallet): Action
    {
        return Action::make('reresolve')
            ->label('Re-resolve via Paystack')
            ->icon('heroicon-o-shield-check')
            ->color('warning')
            ->visible(fn (): bool => Auth::user()?->can('reresolve', $wallet) === true)
            ->requiresConfirmation()
            ->modalHeading('Re-resolve account name')
            ->modalDescription('Calls Paystack bank-resolve. The holder name on file will be overwritten with the canonical resolved name (audit BE-C3). Use when a designer reports the name is wrong, or as a periodic anti-impersonation check.')
            ->action(function () use ($wallet): void {
                $this->doReresolve($wallet);
            });
    }

    private function doReresolve(WalletAccount $wallet): void
    {
        try {
            $previousName = $wallet->account_name;
            $refreshed = app(WalletService::class)->verifyWallet($wallet);

            $this->logAdminAction('wallet.reresolved', $refreshed, [
                'previous_name' => $previousName,
                'new_name' => $refreshed->account_name,
                'previous_verified' => $wallet->is_verified,
                'new_verified' => $refreshed->is_verified,
            ]);

            $changed = $previousName !== $refreshed->account_name;

            FilamentNotification::make()
                ->title($changed ? 'Holder name updated' : 'Holder name confirmed')
                ->body($changed
                    ? 'Was: '.($previousName ?? '(none)').' → now: '.$refreshed->account_name
                    : 'The name on file matches the Paystack-resolved name.')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Wallet re-resolve failed', [
                'wallet_id' => $wallet->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not re-resolve')
                ->body('Paystack rejected the lookup. The phone number may be wrong or Paystack is temporarily unavailable.')
                ->danger()
                ->send();
        }
    }
}
