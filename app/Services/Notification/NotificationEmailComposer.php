<?php

declare(strict_types=1);

namespace App\Services\Notification;

use App\Enums\NotificationType;
use App\Models\User;
use Illuminate\Support\Facades\URL;

/**
 * BE-NIDLO-NOTIF-09 - Composes the email subject + Blade-rendered HTML
 * for a notification. Keeps the per-type wording in ONE place so adding
 * a new NotificationType doesn't require touching ResendMailer or
 * NotificationService.
 *
 * The shape returned by compose() is `{subject, html, unsubscribeUrl}`
 * - ResendMailer takes them as positional args.
 */
class NotificationEmailComposer
{
    /**
     * @param  array<string, mixed>  $data  The notification's `data` payload.
     * @return array{subject: string, html: string, unsubscribeUrl: string}
     */
    public function compose(
        User $recipient,
        NotificationType $type,
        string $title,
        string $body,
        array $data = [],
        ?string $actionUrl = null,
    ): array {
        $subject = $this->subjectFor($type, $title);
        $unsubscribeUrl = $this->buildUnsubscribeUrl($recipient);

        $html = view('emails.notification', [
            'recipient' => $recipient,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'data' => $data,
            'actionUrl' => $actionUrl,
            'actionLabel' => $this->actionLabelFor($type),
            'unsubscribeUrl' => $unsubscribeUrl,
            'frontendUrl' => (string) config('app.frontend_url', config('app.url')),
        ])->render();

        return [
            'subject' => $subject,
            'html' => $html,
            'unsubscribeUrl' => $unsubscribeUrl,
        ];
    }

    /**
     * Builds the signed unsubscribe URL for a user. Token never expires
     * (compliance: a user clicking unsubscribe two years later still
     * works) but the signature pins the user_id so a leaked URL only
     * unsubscribes that one user.
     */
    public function buildUnsubscribeUrl(User $recipient): string
    {
        return URL::signedRoute(
            'notifications.unsubscribe',
            ['user' => $recipient->getKey()],
        );
    }

    private function subjectFor(NotificationType $type, string $fallback): string
    {
        return match ($type) {
            NotificationType::OrderCreated => 'New order on Nidlo',
            NotificationType::OrderStatusChanged => 'Your Nidlo order has an update',
            NotificationType::MessageReceived => 'New message on Nidlo',
            NotificationType::PaymentReceived => 'Payment received',
            NotificationType::PaymentConfirmed => 'Payment confirmed',
            NotificationType::ReviewReceived => 'You have a new review',
            NotificationType::PayoutProcessed => 'Your payout was processed',
            NotificationType::ExternalPaymentRecorded => 'Offline payment recorded',
            NotificationType::VerificationApproved => 'Verification approved',
            NotificationType::VerificationRejected => 'Verification update',
            NotificationType::WalletSetupRequired => 'Set up your payout wallet',
            NotificationType::DisputeResolved => 'Your dispute has been resolved',
            NotificationType::ReviewReminder => 'How did your order turn out?',
            NotificationType::AtelierInvite => "You're invited to join an atelier",
            NotificationType::OrderAssigned => 'You have new work on Nidlo',
            NotificationType::OrderInvite => "You're invited to work on an order",
            NotificationType::OrderCheckIn => 'A check-in is waiting for you',
            NotificationType::CheckInApproved => 'Your check-in was approved',
            NotificationType::ChangesRequested => 'Changes requested on your check-in',
            NotificationType::StageFinished => 'A stage was finished',
            NotificationType::OrderLate => 'An order is past its deadline',
        };
    }

    private function actionLabelFor(NotificationType $type): string
    {
        return match ($type) {
            NotificationType::MessageReceived => 'Open conversation',
            NotificationType::OrderCreated, NotificationType::OrderStatusChanged,
            NotificationType::OrderAssigned, NotificationType::StageFinished,
            NotificationType::OrderLate => 'View order',
            NotificationType::PaymentReceived, NotificationType::PaymentConfirmed,
            NotificationType::ExternalPaymentRecorded => 'View payment',
            NotificationType::PayoutProcessed => 'View payout',
            NotificationType::ReviewReceived => 'See review',
            NotificationType::VerificationApproved, NotificationType::VerificationRejected => 'Verification status',
            NotificationType::WalletSetupRequired => 'Set up wallet',
            NotificationType::DisputeResolved => 'View resolution',
            NotificationType::ReviewReminder => 'Leave a review',
            NotificationType::AtelierInvite, NotificationType::OrderInvite => 'See the invite',
            NotificationType::OrderCheckIn, NotificationType::CheckInApproved,
            NotificationType::ChangesRequested => 'See the check-in',
        };
    }
}
