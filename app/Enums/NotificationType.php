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
    case AtelierInvite = 'atelier_invite';
    case OrderAssigned = 'order_assigned';
    case OrderInvite = 'order_invite';
    case OrderCheckIn = 'order_check_in';
    case CheckInApproved = 'check_in_approved';
    case ChangesRequested = 'changes_requested';
    case StageFinished = 'stage_finished';
    case OrderLate = 'order_late';

    /**
     * The category whose channel choices apply to this type.
     */
    public function category(): NotificationCategory
    {
        return match ($this) {
            self::OrderCreated,
            self::OrderStatusChanged,
            self::VerificationApproved,
            self::VerificationRejected,
            self::DisputeResolved,
            self::AtelierInvite => NotificationCategory::Orders,
            self::OrderAssigned,
            self::OrderInvite,
            self::OrderCheckIn,
            self::CheckInApproved,
            self::ChangesRequested,
            self::StageFinished,
            self::OrderLate => NotificationCategory::Team,
            self::PaymentReceived,
            self::PaymentConfirmed,
            self::PayoutProcessed,
            self::ExternalPaymentRecorded,
            self::WalletSetupRequired => NotificationCategory::Payments,
            self::MessageReceived => NotificationCategory::Messages,
            self::ReviewReceived,
            self::ReviewReminder => NotificationCategory::Reminders,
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
            self::AtelierInvite => 'Atelier Invite',
            self::OrderAssigned => 'New Work',
            self::OrderInvite => 'Work Invite',
            self::OrderCheckIn => 'Check-in',
            self::CheckInApproved => 'Check-in Approved',
            self::ChangesRequested => 'Changes Requested',
            self::StageFinished => 'Stage Finished',
            self::OrderLate => 'Past Deadline',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::OrderCreated, self::OrderStatusChanged, self::OrderAssigned, self::OrderInvite, self::OrderCheckIn,
            self::CheckInApproved, self::ChangesRequested, self::StageFinished => 'package',
            self::OrderLate => 'clock',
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
            self::AtelierInvite => 'users',
        };
    }
}
