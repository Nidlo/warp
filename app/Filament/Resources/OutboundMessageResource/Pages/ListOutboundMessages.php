<?php

declare(strict_types=1);

namespace App\Filament\Resources\OutboundMessageResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Enums\MessageChannel;
use App\Enums\MessageStatus;
use App\Filament\Resources\OutboundMessageResource;
use App\Models\OutboundMessage;
use App\Services\Messaging\OutboundMessageLogger;
use App\Services\Notification\ResendMailer;
use App\Services\Sms\SmsGatewayResolver;
use App\Services\Sms\SmsService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListOutboundMessages extends ListRecords
{
    use LogsAdminActions;

    protected static string $resource = OutboundMessageResource::class;

    protected function getHeaderActions(): array
    {
        // Read-only log: rows are written by the send path, pruned by retention.
        return [];
    }

    /**
     * Re-send a logged message via the right channel, fold the outcome back
     * onto the same row, and audit the privileged action (D-05).
     */
    public function retryRecord(OutboundMessage $record): void
    {
        $success = match ($record->channel) {
            MessageChannel::Sms => app(SmsService::class)->resend($record),
            MessageChannel::Email => app(ResendMailer::class)->resend($record),
        };

        $this->logAdminAction('messaging.retried', $record, [
            'channel' => $record->channel->value,
            'success' => $success,
        ]);

        $notification = Notification::make()
            ->title($success ? 'Message re-sent' : 'Retry failed')
            ->body($success ? null : 'The provider rejected the re-send. See the row error for detail.');

        $success ? $notification->success()->send() : $notification->danger()->send();
    }

    /**
     * Poll the provider for the delivery status of a sent message and store
     * the result. Read-only against the provider; no audit entry needed.
     */
    public function checkStatusRecord(OutboundMessage $record): void
    {
        if ($record->provider_message_id === null) {
            Notification::make()->title('No provider message id to check')->warning()->send();

            return;
        }

        $status = match ($record->channel) {
            MessageChannel::Sms => $this->resolveSmsStatus($record),
            MessageChannel::Email => app(ResendMailer::class)->checkStatus($record->provider_message_id),
        };

        app(OutboundMessageLogger::class)->updateStatus($record, $status);

        Notification::make()
            ->title("Provider reported: {$status->label()}")
            ->success()
            ->send();
    }

    private function resolveSmsStatus(OutboundMessage $record): MessageStatus
    {
        $provider = $record->provider ?? 'none';
        if (! in_array($provider, SmsGatewayResolver::SUPPORTED, true)) {
            return MessageStatus::Unknown;
        }

        return app(SmsGatewayResolver::class)
            ->resolve($provider)
            ->checkStatus((string) $record->provider_message_id);
    }
}
