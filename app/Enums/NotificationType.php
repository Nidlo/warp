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

    /**
     * Default channels for this notification type.
     *
     * @return array<string>
     */
    public function defaultChannels(): array
    {
        return match ($this) {
            // Messages have their own real-time — push only by default
            self::MessageReceived => ['push'],
            // All other types get both push and SMS
            default => ['push', 'sms'],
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
        };
    }
}
