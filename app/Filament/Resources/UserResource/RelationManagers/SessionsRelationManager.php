<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\RelationManagers;

use App\Concerns\LogsAdminActions;
use App\Models\User;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * Active Sanctum tokens for this user. Per-token revoke is the granular
 * alternative to "force-logout all devices" - surface the device label,
 * last_used_at + IP (if recorded), so support can pick the suspicious one.
 */
class SessionsRelationManager extends RelationManager
{
    use LogsAdminActions;

    protected static string $relationship = 'tokens';

    protected static ?string $title = 'Active tokens (Sanctum)';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->defaultSort('last_used_at', 'desc')
            ->columns([
                TextColumn::make('name')->label('Device label')->placeholder('-'),
                TextColumn::make('last_used_at')->since()->placeholder('Never used'),
                TextColumn::make('expires_at')->dateTime()->placeholder('No expiry'),
                TextColumn::make('created_at')->label('Issued')->since()->sortable(),
            ])
            ->headerActions([])
            ->actions([
                Action::make('revoke')
                    ->label('Revoke')
                    ->icon('heroicon-o-x-circle')
                    ->iconButton()
                    ->tooltip('Revoke')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (): bool => Auth::user()?->can('forceLogout', $this->getOwnerRecord()) === true)
                    ->action(function (PersonalAccessToken $token): void {
                        $this->doRevoke($token);
                    }),
            ])
            ->bulkActions([]);
    }

    private function doRevoke(PersonalAccessToken $token): void
    {
        try {
            $tokenName = $token->name;
            $token->delete();

            /** @var User $owner */
            $owner = $this->getOwnerRecord();

            $this->logAdminAction('user.token_revoked', $owner, [
                'token_name' => $tokenName,
                'token_id' => $token->id,
            ]);
        } catch (Throwable $e) {
            Log::error('Token revoke failed', [
                'token_id' => $token->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);
        }
    }
}
