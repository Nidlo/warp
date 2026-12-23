<?php

declare(strict_types=1);

namespace App\Filament\Resources\DesignerInvitationResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\DesignerInvitationResource;
use App\Models\DesignerInvitation;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Auth;

class ListDesignerInvitations extends ListRecords
{
    use LogsAdminActions;

    protected static string $resource = DesignerInvitationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('issue')
                ->label('Issue invite')
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => Auth::user()?->can('create', DesignerInvitation::class) === true)
                ->form([
                    TextInput::make('note')
                        ->label('Who is it for?')
                        ->helperText('Shown in this list so you can tell invites apart.')
                        ->maxLength(200),
                    TextInput::make('expires_in_days')
                        ->label('Expires after (days)')
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(365)
                        ->default(30),
                ])
                ->action(function (array $data): void {
                    /** @var User|null $admin */
                    $admin = Auth::user();
                    $days = isset($data['expires_in_days']) ? (int) $data['expires_in_days'] : null;

                    ['invitation' => $invitation, 'code' => $code] = DesignerInvitation::issue(
                        $admin,
                        $data['note'] ?? null,
                        $days !== null ? now()->addDays($days) : null,
                    );

                    $this->logAdminAction('designer_invitation.issued', $invitation, [
                        'expires_at' => $invitation->expires_at?->toIso8601String(),
                    ]);

                    FilamentNotification::make()
                        ->title('Invite code: '.$code)
                        ->body('Copy it now and send it to the designer. It will not be shown again.')
                        ->success()
                        ->persistent()
                        ->send();
                }),
        ];
    }
}
