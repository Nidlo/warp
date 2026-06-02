<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\UserResource;
use App\Http\Controllers\Admin\ImpersonationController;
use App\Jobs\PurgeUserCascadeJob;
use App\Models\ClientProfile;
use App\Models\DesignerProfile;
use App\Models\Measurement;
use App\Models\Message;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\User;
use App\Models\VerificationDocument;
use App\Models\WalletAccount;
use App\Services\Auth\AuthService;
use App\Services\Auth\UserMergeService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ViewUser extends ViewRecord
{
    use LogsAdminActions;

    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        /** @var User $user */
        $user = $this->getRecord();

        // 12 header actions on one row truncates / clips the destructive
        // ones (RTBF was rendering halved). Keep the lifecycle actions
        // inline; tuck moderation / debug / GDPR / impersonate into an
        // ActionGroup dropdown that surfaces a "More actions" button.
        return [
            EditAction::make(),
            $this->restoreAction($user),
            $this->suspendAction($user),
            $this->unsuspendAction($user),
            ActionGroup::make([
                $this->warnUserAction($user),
                $this->suspendFromModerationAction($user),
                $this->sendNotificationAction($user),
                $this->forceLogoutAction($user),
                $this->impersonateAction($user),
                $this->mergeAccountAction($user),
                $this->trustLevelAction($user),
                $this->gdprExportAction($user),
                $this->rtbfAction($user),
            ])
                ->label('More actions')
                ->icon('heroicon-m-ellipsis-vertical')
                ->color('gray')
                ->button(),
        ];
    }

    /**
     * QA-AD-USER-005 / BE-NIDLO-AUTH-05 - Merge a duplicate account into
     * the user currently being viewed (the WINNER). Super-admin only.
     * Loser is picked via Select-with-search; the merge cascades all
     * data the loser owns (orders / payments / payouts / messages /
     * conversations / measurements / verification / wallet) onto winner
     * and soft-deletes the loser. Audit trail attribution
     * (audit_logs.actor_id, etc) stays on the loser.
     */
    private function mergeAccountAction(User $user): Action
    {
        return Action::make('merge_account')
            ->label('Merge duplicate account into this user')
            ->icon('heroicon-o-arrows-right-left')
            ->color('danger')
            ->visible(fn (): bool => Auth::user()?->hasRole('super-admin') === true && ! $user->trashed())
            ->requiresConfirmation()
            ->modalHeading("Merge duplicate into {$user->getFilamentName()}")
            ->modalDescription('Pick the duplicate (loser) account to merge in. Their orders, payments, payouts, messages, measurements, verification documents, wallet balance and OAuth identity will move onto this user. The loser is then soft-deleted. Audit trail attribution stays untouched. The action is irreversible without a manual restore.')
            ->form([
                Select::make('loser_id')
                    ->label('Duplicate (loser) account')
                    ->placeholder('Search by email, phone, or name')
                    ->searchable()
                    ->required()
                    ->getSearchResultsUsing(function (string $search) use ($user): array {
                        return User::query()
                            ->where('id', '!=', $user->getKey())
                            ->where(function ($q) use ($search): void {
                                // Phone + email are encrypted after Inc 1D.
                                // Substring search is incompatible with the
                                // non-deterministic ciphertext; exact-match by
                                // phone (E.164) or email when the operator
                                // pastes a recognisable value, otherwise fall
                                // back to name search.
                                $lookup = app(\App\Services\Security\PiiLookupService::class);
                                $trimmed = trim($search);

                                if ($trimmed !== '' && str_starts_with($trimmed, '+')) {
                                    $q->orWhere('phone_hash', $lookup->forPhone($trimmed));
                                }
                                if (filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false) {
                                    $q->orWhere('email_hash', $lookup->forEmail(mb_strtolower($trimmed)));
                                }
                                $q->orWhere('first_name', 'ilike', "%{$search}%")
                                    ->orWhere('last_name', 'ilike', "%{$search}%");
                            })
                            ->limit(20)
                            ->get()
                            ->mapWithKeys(fn (User $u) => [
                                $u->id => sprintf('%s - %s / %s', $u->getFilamentName(), $u->email ?? '-', $u->phone ?? '-'),
                            ])
                            ->toArray();
                    })
                    ->getOptionLabelUsing(function ($value): ?string {
                        $u = User::query()->find($value);

                        return $u ? sprintf('%s - %s', $u->getFilamentName(), $u->email ?? $u->phone ?? '-') : null;
                    }),
            ])
            ->action(function (array $data) use ($user): void {
                $loser = User::query()->find($data['loser_id']);
                if ($loser === null) {
                    \Filament\Notifications\Notification::make()
                        ->title('Loser account not found')
                        ->danger()
                        ->send();

                    return;
                }

                try {
                    $counts = app(UserMergeService::class)->merge($user, $loser);

                    \Filament\Notifications\Notification::make()
                        ->title('Accounts merged')
                        ->body(sprintf(
                            'Migrated %d order(s), %d payment(s), %d message(s). Loser soft-deleted. Audit-logged.',
                            ($counts['orders_as_client'] ?? 0) + ($counts['orders_as_designer'] ?? 0),
                            $counts['payments'] ?? 0,
                            $counts['messages_sent'] ?? 0,
                        ))
                        ->success()
                        ->send();
                } catch (Throwable $e) {
                    Log::error('User merge failed', [
                        'winner_id' => $user->id,
                        'loser_id' => $loser->id,
                        'actor_id' => Auth::id(),
                        'exception' => $e->getMessage(),
                    ]);

                    \Filament\Notifications\Notification::make()
                        ->title('Merge failed')
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * QA-AD-USER-012 - Audit-logged impersonation. Hidden when:
     *   - the actor is not super-admin (canImpersonate returns false), OR
     *   - the target is the actor themselves, OR
     *   - the target cannot be impersonated (admin role / deactivated).
     * The controller re-validates all of these - the visible() filter is
     * UX, not authorization.
     */
    private function impersonateAction(User $user): Action
    {
        return Action::make('impersonate')
            ->label('Impersonate user')
            ->icon('heroicon-o-user-circle')
            ->color('warning')
            ->visible(fn (): bool => Auth::user()?->canImpersonate() === true
                && Auth::id() !== $user->getKey()
                && $user->canBeImpersonated())
            ->requiresConfirmation()
            ->modalHeading("Impersonate {$user->getFilamentName()}")
            ->modalDescription('You will be logged in as this user and redirected to the Nidlo PWA. The PWA shares the backend session cookie via Sanctum, so it will render as the impersonated user without any frontend tweak. To return to your admin session, navigate to <backend-url>/admin/impersonate-stop in your browser.')
            ->action(fn () => app(ImpersonationController::class)->start($user));
    }

    private function warnUserAction(User $user): Action
    {
        return Action::make('warn_user')
            ->label('Warn user')
            ->icon('heroicon-o-exclamation-triangle')
            ->color('warning')
            ->visible(fn (): bool => ! $user->trashed()
                && Auth::user()?->can('deactivate', $user) === true)
            ->requiresConfirmation()
            ->modalHeading('Warn user (moderation)')
            ->modalDescription('Increments warning_count and audit-logs the warning. 3 warnings auto-suspend for 24 hours.')
            ->form([
                Textarea::make('reason')
                    ->label('Reason')
                    ->required()
                    ->minLength(5)
                    ->maxLength(500),
            ])
            ->action(function (array $data) use ($user): void {
                try {
                    app(\App\Services\Moderation\ModerationService::class)
                        ->warnUser($user, Auth::user(), $data['reason']);
                    \Filament\Notifications\Notification::make()
                        ->title('User warned')
                        ->body('Warning recorded. 3 warnings = auto-suspend.')
                        ->success()
                        ->send();
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('Warn user failed', ['user_id' => $user->id, 'exception' => $e->getMessage()]);
                    \Filament\Notifications\Notification::make()
                        ->title('Could not warn user')
                        ->danger()
                        ->send();
                }
            });
    }

    private function suspendFromModerationAction(User $user): Action
    {
        return Action::make('suspend_from_moderation')
            ->label('Suspend (moderation)')
            ->icon('heroicon-o-no-symbol')
            ->color('danger')
            ->visible(fn (): bool => $user->deactivated_at === null
                && Auth::user()?->can('suspend', $user) === true)
            ->requiresConfirmation()
            ->modalHeading('Suspend (moderation context)')
            ->modalDescription('Same effect as the direct Suspend action, but writes a distinct audit-log key (user.suspended_via_moderation) so audit reports can split mod-triggered suspends from admin-direct ones.')
            ->form([
                Textarea::make('reason')
                    ->label('Reason')
                    ->required()
                    ->minLength(5)
                    ->maxLength(500),
            ])
            ->action(function (array $data) use ($user): void {
                try {
                    app(\App\Services\Moderation\ModerationService::class)
                        ->suspendFromModeration($user, Auth::user(), $data['reason']);
                    \Filament\Notifications\Notification::make()
                        ->title('User suspended (moderation)')
                        ->success()
                        ->send();
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('Suspend (mod) failed', ['user_id' => $user->id, 'exception' => $e->getMessage()]);
                    \Filament\Notifications\Notification::make()
                        ->title('Could not suspend user')
                        ->danger()
                        ->send();
                }
            });
    }

    private function sendNotificationAction(User $user): Action
    {
        return Action::make('send_notification')
            ->label('Send notification')
            ->icon('heroicon-o-paper-airplane')
            ->color('info')
            ->visible(fn (): bool => ! $user->trashed()
                && Auth::user()?->can('deactivate', $user) === true)
            ->requiresConfirmation()
            ->modalHeading('Send notification to user')
            ->modalDescription('Manually dispatches a notification via NotificationService - writes to the in-app feed unconditionally; push + SMS depend on the user\'s preferences and quiet hours. Audit-logged.')
            ->form([
                \Filament\Forms\Components\Select::make('type')
                    ->label('Notification type')
                    ->options(self::notificationTypeOptions())
                    ->required(),
                \Filament\Forms\Components\TextInput::make('title')
                    ->required()
                    ->maxLength(120),
                Textarea::make('body')
                    ->required()
                    ->minLength(5)
                    ->maxLength(500),
            ])
            ->action(function (array $data) use ($user): void {
                try {
                    $type = \App\Enums\NotificationType::from($data['type']);
                    app(\App\Services\Notification\NotificationService::class)->send(
                        user: $user,
                        type: $type,
                        title: $data['title'],
                        body: $data['body'],
                        data: ['source' => 'admin_dispatch'],
                    );

                    $this->logAdminAction('admin.notification_sent', $user, [
                        'recipient_id' => $user->id,
                        'type' => $type->value,
                        'title' => $data['title'],
                    ]);

                    \Filament\Notifications\Notification::make()
                        ->title('Notification sent')
                        ->body('Recipient: '.($user->full_name ?? $user->email ?? $user->phone))
                        ->success()
                        ->send();
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('Send notification failed', [
                        'user_id' => $user->id,
                        'exception' => $e->getMessage(),
                    ]);

                    \Filament\Notifications\Notification::make()
                        ->title('Could not send notification')
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * @return array<string, string>
     */
    private static function notificationTypeOptions(): array
    {
        return collect(\App\Enums\NotificationType::cases())
            ->reject(fn (\App\Enums\NotificationType $t) => $t === \App\Enums\NotificationType::MessageReceived)
            ->mapWithKeys(fn (\App\Enums\NotificationType $t) => [$t->value => $t->label()])
            ->toArray();
    }

    private function restoreAction(User $user): Action
    {
        return Action::make('restore')
            ->label('Restore (undo RTBF)')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('success')
            ->visible(fn (): bool => $user->trashed()
                && Auth::user()?->can('restore', $user) === true)
            ->requiresConfirmation()
            ->modalHeading('Undo right-to-be-forgotten')
            ->modalDescription('Brings the user back into the active set. Their orders / payments / messages were never touched (the cascade only logs intent today). Use this if RTBF was a mistake or the user reversed their request within the recovery window.')
            ->form([
                Textarea::make('reason')
                    ->label('Why is this being reversed?')
                    ->placeholder('User retracted GDPR request via support ticket #456 dated 2026-05-04, identity re-verified.')
                    ->required()
                    ->minLength(10)
                    ->maxLength(500),
            ])
            ->action(function (array $data) use ($user): void {
                $this->doRestore($user, $data['reason']);
            });
    }

    private function suspendAction(User $user): Action
    {
        return Action::make('suspend')
            ->label('Suspend')
            ->icon('heroicon-o-no-symbol')
            ->color('danger')
            ->visible(fn (): bool => $user->deactivated_at === null
                && Auth::user()?->can('suspend', $user) === true)
            ->requiresConfirmation()
            ->modalHeading('Suspend user')
            ->modalDescription('Sets deactivated_at, revokes every Sanctum token, and clears every active session. The user will be logged out everywhere on their next request.')
            ->form([
                Textarea::make('reason')
                    ->label('Reason')
                    ->placeholder('Why is this user being suspended?')
                    ->required()
                    ->minLength(5)
                    ->maxLength(500),
            ])
            ->action(function (array $data) use ($user): void {
                $this->doSuspend($user, $data['reason']);
            });
    }

    private function unsuspendAction(User $user): Action
    {
        return Action::make('unsuspend')
            ->label('Unsuspend')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->visible(fn (): bool => $user->deactivated_at !== null
                && Auth::user()?->can('suspend', $user) === true)
            ->requiresConfirmation()
            ->action(function () use ($user): void {
                $this->doUnsuspend($user);
            });
    }

    private function forceLogoutAction(User $user): Action
    {
        return Action::make('force_logout')
            ->label('Force-logout all devices')
            ->icon('heroicon-o-arrow-right-on-rectangle')
            ->color('warning')
            ->visible(fn (): bool => Auth::user()?->can('forceLogout', $user) === true)
            ->requiresConfirmation()
            ->modalDescription('Account stays active. Just clears every Sanctum token + session row so the user must log in again on their next request. Use when a phone is reported stolen.')
            ->action(function () use ($user): void {
                $this->doForceLogout($user);
            });
    }

    private function trustLevelAction(User $user): Action
    {
        return Action::make('trust_level')
            ->label('Set trust level')
            ->icon('heroicon-o-shield-check')
            ->color('info')
            ->visible(fn (): bool => Auth::user()?->can('trustLevel', $user) === true)
            ->form([
                Select::make('trust_level')
                    ->label('Trust level')
                    ->options([
                        'new' => 'New',
                        'standard' => 'Standard',
                        'trusted' => 'Trusted',
                        'restricted' => 'Restricted',
                    ])
                    ->default(fn (): string => $user->trust_level ?? 'new')
                    ->required(),
            ])
            ->action(function (array $data) use ($user): void {
                $this->doTrustLevel($user, $data['trust_level']);
            });
    }

    private function gdprExportAction(User $user): Action
    {
        return Action::make('gdpr_export')
            ->label('GDPR data export')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->visible(fn (): bool => Auth::user()?->can('gdprExport', $user) === true)
            ->requiresConfirmation()
            ->modalHeading('Generate GDPR export')
            ->modalDescription('Builds a JSON dump of every record we hold for this user (orders, payments, payouts, messages, measurements, verification, wallets) and downloads it. The action is audit-logged with record counts.')
            ->action(fn () => $this->doGdprExport($user));
    }

    private function rtbfAction(User $user): Action
    {
        return Action::make('rtbf')
            ->label('Right-to-be-forgotten')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn (): bool => $user->deleted_at === null
                && Auth::user()?->can('rtbf', $user) === true)
            ->requiresConfirmation()
            ->modalHeading('Right-to-be-forgotten - irreversible after 30 days')
            ->modalDescription('Soft-deletes the user immediately and dispatches a cascade job that will (once Fitscan + ImageKit clients ship) purge body scans and uploaded media. Until those clients exist, the daily orphan-cleanup cron handles it. Super-admin only.')
            ->form([
                Textarea::make('reason')
                    ->label('Verified GDPR request reason')
                    ->placeholder('e.g. Email request from user dated 2026-05-04, identity verified via SMS code.')
                    ->required()
                    ->minLength(20)
                    ->maxLength(1000),
            ])
            ->action(function (array $data) use ($user): void {
                $this->doRtbf($user, $data['reason']);
            });
    }

    // ── Action handlers ───────────────────────────────────────────────

    private function doSuspend(User $user, string $reason): void
    {
        try {
            $user->update(['deactivated_at' => now()]);
            $sessionsCleared = app(AuthService::class)->signOutAllDevices($user);

            $this->logAdminAction('user.suspended', $user, [
                'reason' => $reason,
                'sessions_cleared' => $sessionsCleared,
            ]);

            FilamentNotification::make()
                ->title('User suspended')
                ->body("Cleared {$sessionsCleared} active session(s).")
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('User suspend failed', [
                'user_id' => $user->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not suspend user')
                ->danger()
                ->send();
        }
    }

    private function doUnsuspend(User $user): void
    {
        try {
            $user->update(['deactivated_at' => null]);

            $this->logAdminAction('user.unsuspended', $user, []);

            FilamentNotification::make()
                ->title('User unsuspended')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('User unsuspend failed', [
                'user_id' => $user->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not unsuspend user')
                ->danger()
                ->send();
        }
    }

    private function doForceLogout(User $user): void
    {
        try {
            $sessionsCleared = app(AuthService::class)->signOutAllDevices($user);

            $this->logAdminAction('user.force_logout', $user, [
                'sessions_cleared' => $sessionsCleared,
            ]);

            FilamentNotification::make()
                ->title('Devices logged out')
                ->body("Cleared {$sessionsCleared} active session(s). Account remains active.")
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Force-logout failed', [
                'user_id' => $user->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not log out devices')
                ->danger()
                ->send();
        }
    }

    private function doTrustLevel(User $user, string $newLevel): void
    {
        try {
            $previous = $user->trust_level;
            $user->update(['trust_level' => $newLevel]);

            $this->logAdminAction('user.trust_level_changed', $user, [
                'previous' => $previous,
                'new' => $newLevel,
            ]);

            FilamentNotification::make()
                ->title('Trust level updated')
                ->body("From {$previous} to {$newLevel}.")
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Trust level change failed', [
                'user_id' => $user->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not update trust level')
                ->danger()
                ->send();
        }
    }

    private function doGdprExport(User $user): StreamedResponse
    {
        $payload = [
            'exported_at' => now()->toIso8601String(),
            'exported_by' => Auth::id(),
            'user' => $user->only([
                'id', 'phone', 'email', 'first_name', 'last_name', 'other_names',
                'country_code', 'city', 'is_verified', 'trust_level',
                'onboarded_at', 'last_active_at', 'deactivated_at',
                'terms_accepted_at', 'terms_accepted_version', 'created_at',
            ]),
            'designer_profile' => DesignerProfile::query()->where('user_id', $user->id)->first()?->toArray(),
            'client_profile' => ClientProfile::query()->where('user_id', $user->id)->first()?->toArray(),
            'orders_as_client' => Order::query()->where('client_id', $user->id)->get()->toArray(),
            'orders_as_designer' => Order::query()->where('designer_id', $user->id)->get()->toArray(),
            'payments' => Payment::query()->where('payer_id', $user->id)->get()->toArray(),
            'payouts' => Payout::query()->where('designer_id', $user->id)->get()->toArray(),
            'messages_sent' => Message::query()->where('sender_id', $user->id)->get()->toArray(),
            'measurements' => Measurement::query()->where('user_id', $user->id)->get()->toArray(),
            'verification_documents' => VerificationDocument::query()->where('user_id', $user->id)->get()->toArray(),
            'wallet_accounts' => WalletAccount::query()->where('user_id', $user->id)->get()->toArray(),
        ];

        $counts = [
            'orders_as_client' => count($payload['orders_as_client']),
            'orders_as_designer' => count($payload['orders_as_designer']),
            'payments' => count($payload['payments']),
            'payouts' => count($payload['payouts']),
            'messages' => count($payload['messages_sent']),
            'measurements' => count($payload['measurements']),
            'verification_documents' => count($payload['verification_documents']),
            'wallet_accounts' => count($payload['wallet_accounts']),
        ];

        $this->logAdminAction('user.gdpr_exported', $user, ['record_counts' => $counts]);

        $filename = sprintf('gdpr-export-%s-%s.json', $user->id, now()->format('Y-m-d'));
        $body = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return response()->streamDownload(
            fn () => print ($body),
            $filename,
            ['Content-Type' => 'application/json'],
        );
    }

    private function doRestore(User $user, string $reason): void
    {
        try {
            $user->restore();

            $this->logAdminAction('user.rtbf_restored', $user, [
                'reason' => $reason,
            ]);

            FilamentNotification::make()
                ->title('User restored')
                ->body('Account is active again. Tokens were not re-issued - the user will sign in normally on their next request.')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('User restore failed', [
                'user_id' => $user->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not restore user')
                ->danger()
                ->send();
        }
    }

    private function doRtbf(User $user, string $reason): void
    {
        try {
            $beforeCounts = [
                'verification_documents' => $user->verificationDocuments()->count(),
                'measurements' => $user->measurements()->count(),
                'wallet_accounts' => $user->walletAccounts()->count(),
            ];

            // Soft-delete the user; the existing 30-day recovery window
            // applies. Real cascade lands once Fitscan + ImageKit clients
            // ship - until then the queued job logs intent.
            $user->delete();
            app(AuthService::class)->signOutAllDevices($user);
            PurgeUserCascadeJob::dispatch($user->id);

            $this->logAdminAction('user.rtbf_initiated', $user, [
                'reason' => $reason,
                'before_counts' => $beforeCounts,
                'cascade_job' => 'PurgeUserCascadeJob',
            ]);

            FilamentNotification::make()
                ->title('RTBF cascade dispatched')
                ->body('User soft-deleted. Cascade job queued for Fitscan + ImageKit cleanup. Audit logged.')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('RTBF failed', [
                'user_id' => $user->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not initiate RTBF')
                ->body('No changes were saved. Check storage/logs/laravel.log.')
                ->danger()
                ->send();
        }
    }
}
