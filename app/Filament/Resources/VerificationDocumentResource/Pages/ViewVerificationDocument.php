<?php

declare(strict_types=1);

namespace App\Filament\Resources\VerificationDocumentResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Enums\DocumentStatus;
use App\Enums\NotificationType;
use App\Filament\Resources\VerificationDocumentResource;
use App\Models\VerificationDocument;
use App\Services\Notification\NotificationService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ViewVerificationDocument extends ViewRecord
{
    use LogsAdminActions;

    protected static string $resource = VerificationDocumentResource::class;

    protected function getHeaderActions(): array
    {
        /** @var VerificationDocument $document */
        $document = $this->getRecord();

        return [
            $this->approveAction($document),
            $this->rejectAction($document),
        ];
    }

    private function approveAction(VerificationDocument $document): Action
    {
        return Action::make('approve')
            ->label('Approve')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->visible(fn (): bool => $document->status === DocumentStatus::Pending
                && Auth::user()?->can('verification.approve', $document) === true)
            ->requiresConfirmation()
            ->modalHeading('Approve verification document')
            ->modalDescription('This sets the designer is_verified = true and notifies them. Continue?')
            ->action(function () use ($document): void {
                $this->doApprove($document);
            });
    }

    private function rejectAction(VerificationDocument $document): Action
    {
        return Action::make('reject')
            ->label('Reject')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            ->visible(fn (): bool => $document->status === DocumentStatus::Pending
                && Auth::user()?->can('verification.reject', $document) === true)
            ->form([
                Select::make('reason_code')
                    ->label('Reason')
                    ->options([
                        'unreadable' => 'Unreadable',
                        'expired' => 'Expired',
                        'wrong_type' => 'Wrong type',
                        'forged' => 'Forged',
                        'other' => 'Other',
                    ])
                    ->required(),
                Textarea::make('rejection_notes')
                    ->label('Notes (required when reason is Other)')
                    ->maxLength(500)
                    ->required(fn (callable $get): bool => $get('reason_code') === 'other'),
            ])
            ->action(function (array $data) use ($document): void {
                $this->doReject($document, $data);
            });
    }

    private function doApprove(VerificationDocument $document): void
    {
        try {
            DB::transaction(function () use ($document): void {
                $document->update([
                    'status' => DocumentStatus::Approved,
                    'rejection_reason' => null,
                    'reviewed_at' => now(),
                    'reviewed_by' => Auth::id(),
                ]);

                $document->user->update(['is_verified' => true]);
            });

            $this->logAdminAction('verification.approved', $document, [
                'document_type' => $document->type->value,
                'designer_id' => $document->user_id,
            ]);

            $this->dispatchNotification(
                $document,
                NotificationType::VerificationApproved,
                'You\'re verified!',
                'Your verification document was approved. The verified badge now shows on your profile.',
            );

            FilamentNotification::make()
                ->title('Document approved')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Verification approval failed', [
                'document_id' => $document->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not approve document')
                ->body('Something went wrong. Please try again or contact support.')
                ->danger()
                ->send();
        }
    }

    /**
     * @param  array{reason_code: string, rejection_notes?: string|null}  $data
     */
    private function doReject(VerificationDocument $document, array $data): void
    {
        $reasonCode = $data['reason_code'];
        $notes = trim((string) ($data['rejection_notes'] ?? ''));
        $composedReason = $notes !== '' ? "{$reasonCode}: {$notes}" : "{$reasonCode}:";

        try {
            $document->update([
                'status' => DocumentStatus::Rejected,
                'rejection_reason' => $composedReason,
                'reviewed_at' => now(),
                'reviewed_by' => Auth::id(),
            ]);

            $this->logAdminAction('verification.rejected', $document, [
                'document_type' => $document->type->value,
                'designer_id' => $document->user_id,
                'reason_code' => $reasonCode,
                'has_notes' => $notes !== '',
            ]);

            $this->dispatchNotification(
                $document,
                NotificationType::VerificationRejected,
                'Verification needs another look',
                $this->humanReasonForUser($reasonCode).' Please re-upload from your profile.',
            );

            FilamentNotification::make()
                ->title('Document rejected')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Verification rejection failed', [
                'document_id' => $document->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not reject document')
                ->body('Something went wrong. Please try again or contact support.')
                ->danger()
                ->send();
        }
    }

    private function dispatchNotification(
        VerificationDocument $document,
        NotificationType $type,
        string $title,
        string $body,
    ): void {
        try {
            app(NotificationService::class)->send(
                user: $document->user,
                type: $type,
                title: $title,
                body: $body,
                data: [
                    'document_id' => $document->id,
                    'document_type' => $document->type->value,
                ],
                actionUrl: '/profile',
            );
        } catch (Throwable $e) {
            // The action itself succeeded — notification fanout is best-effort.
            Log::warning('Verification notification dispatch failed', [
                'document_id' => $document->id,
                'type' => $type->value,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    private function humanReasonForUser(string $code): string
    {
        return match ($code) {
            'unreadable' => 'The document was unreadable.',
            'expired' => 'The document appears to have expired.',
            'wrong_type' => 'The document type did not match what we asked for.',
            'forged' => 'We could not verify the document.',
            default => 'We need a clearer copy of the document.',
        };
    }
}
