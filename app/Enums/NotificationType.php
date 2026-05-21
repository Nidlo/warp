<?php

declare(strict_types=1);

namespace App\Enums;

enum NotificationType: string
{
    case OrderCreated = 'order_created';
    case OrderStatusChanged = 'order_status_changed';
    case MessageReceived = 'message_received';
    case PaymentReceived = 'payment_received';
    case PaymentConfirmed = 'payment_confirmed';
    case ReviewReceived = 'review_received';
    case PayoutProcessed = 'payout_processed';
    case ExternalPaymentRecorded = 'external_payment_recorded';
    case VerificationApproved = 'verification_approved';
    case VerificationRejected = 'verification_rejected';
    case WalletSetupRequired = 'wallet_setup_required';
    case DisputeResolved = 'dispute_resolved';
    case ReviewReminder = 'review_reminder';

    /**
     * Default channels for this notification type.
     *
     * BE-NIDLO-NOTIF-09: rebalanced for Resend rollout. Email is on
     * by default for the operationally important types (orders,
     * payments, payouts, verification, disputes) since a logged-out
     * user checking their email expects to see them. SMS is reserved
     * for the highest-stakes monetary events (payment received,
     * payout processed) where the user wants the multi-channel
     * confirmation even if their phone is dead. Messages stay
     * push-only, too chatty for email/SMS.
     *
     * @return array<string>
     */
    public function defaultChannels(): array
    {
        return match ($this) {
            self::MessageReceived => ['push'],
            self::PaymentReceived,
            self::PayoutProcessed => ['push', 'email', 'sms'],
            default => ['push', 'email'],
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::OrderCreated => 'New Order',
            self::OrderStatusChanged => 'Order Update',
            self::MessageReceived => 'New Message',
            self::PaymentReceived => 'Payment Received',
            self::PaymentConfirmed => 'Payment Confirmed',
            self::ReviewReceived => 'New Review',
            self::PayoutProcessed => 'Payout Processed',
            self::ExternalPaymentRecorded => 'Offline Payment Recorded',
            self::VerificationApproved => 'Verification Approved',
            self::VerificationRejected => 'Verification Update',
            self::WalletSetupRequired => 'Wallet Setup Required',
            self::DisputeResolved => 'Dispute Resolved',
            self::ReviewReminder => 'Share your review',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::OrderCreated, self::OrderStatusChanged => 'package',
            self::MessageReceived => 'message-square',
            self::PaymentReceived, self::PaymentConfirmed => 'credit-card',
            self::ReviewReceived => 'star',
            self::PayoutProcessed => 'wallet',
            self::ExternalPaymentRecorded => 'banknote',
            self::VerificationApproved => 'shield-check',
            self::VerificationRejected => 'shield-alert',
            self::WalletSetupRequired => 'wallet',
            self::DisputeResolved => 'gavel',
            self::ReviewReminder => 'star',
        };
    }
}
