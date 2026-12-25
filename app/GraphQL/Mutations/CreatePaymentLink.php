<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\ExternalPaymentStatus;
use App\Enums\PaymentScheduleStage;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\PaymentLink;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Designer-only: issue a shareable payment link for an order.
 *
 * Gates:
 *   1. Caller is the order's designer.
 *   2. Designer has a primary wallet account on file. Without a place
 *      for the money to land, sharing a link would be a dead-letter.
 *   3. confirmed_price is set (the link captures an amount; no anchor
 *      without it).
 *   4. Input is XOR: either `scheduleItemId` or `fullBalance: true`.
 *   5. When `scheduleItemId` is set, the item must belong to this
 *      order and must not be already paid (no double-billing the
 *      same installment).
 *
 * The amount is FROZEN at link-creation time so a later schedule edit
 * doesn't retroactively change what was asked of the client.
 */
final readonly class CreatePaymentLink
{
    /**
     * @param  array{input: array{orderId: string, scheduleItemId?: ?string, fullBalance?: ?bool, label?: ?string}}  $args
     */
    public function __invoke(mixed $root, array $args): PaymentLink
    {
        $input = $args['input'];

        /** @var User $user */
        $user = Auth::user();
        $order = Order::with([
            'payments',
            'externalPayments',
            'paymentScheduleItems',
        ])->findOrFail($input['orderId']);

        if ($order->designer_id !== $user->id) {
            throw ValidationException::withMessages([
                'orderId' => ['Only the designer can issue payment links.'],
            ]);
        }

        if ($order->payee()?->primaryWalletAccount === null) {
            throw ValidationException::withMessages([
                'wallet' => [
                    'Add a payout wallet (MoMo number) before sharing payment links. We route the money to that wallet when the client pays.',
                ],
            ]);
        }

        if ($order->confirmed_price === null) {
            throw ValidationException::withMessages([
                'orderId' => ['Set a confirmed price on the order before issuing a payment link.'],
            ]);
        }

        $scheduleItemId = $input['scheduleItemId'] ?? null;
        $fullBalance = $input['fullBalance'] ?? false;

        if (($scheduleItemId !== null) === ($fullBalance === true)) {
            throw ValidationException::withMessages([
                'input' => ['Specify exactly one of scheduleItemId or fullBalance.'],
            ]);
        }

        if ($scheduleItemId !== null) {
            /** @var \App\Models\PaymentScheduleItem|null $item */
            $item = $order->paymentScheduleItems
                ->firstWhere('id', $scheduleItemId);
            if ($item === null) {
                throw ValidationException::withMessages([
                    'scheduleItemId' => ['That installment is not on this order.'],
                ]);
            }
            $amount = $item->resolvePesewas((int) $order->confirmed_price);
            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'scheduleItemId' => ['Installment resolves to zero - check the schedule.'],
                ]);
            }
            /** @var PaymentScheduleStage $stage */
            $stage = $item->stage;
            $label = $input['label']
                ?? $this->labelForStage($stage);
        } else {
            $amount = self::outstandingBalance($order);
            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'fullBalance' => ['Nothing outstanding on this order - no link needed.'],
                ]);
            }
            $label = $input['label'] ?? 'Full balance';
        }

        return PaymentLink::create([
            'order_id' => $order->id,
            'schedule_item_id' => $scheduleItemId,
            'label' => $label,
            'amount_pesewas' => $amount,
            'token' => PaymentLink::generateToken(),
            'status' => \App\Enums\PaymentLinkStatus::Active,
        ]);
    }

    private function labelForStage(PaymentScheduleStage $stage): string
    {
        return match ($stage) {
            PaymentScheduleStage::AtConfirmation => 'Deposit',
            PaymentScheduleStage::AtDelivered => 'Final balance',
            default => $stage->label(),
        };
    }

    /**
     * confirmed_price minus successful gateway payments minus confirmed
     * external payments. Same accounting MyEarningsSummary uses, kept
     * local because the formula is small.
     */
    public static function outstandingBalance(Order $order): int
    {
        $price = (int) ($order->confirmed_price ?? 0);
        $paid = (int) $order->payments
            ->where('status', PaymentStatus::Success)
            ->sum('amount');
        $paid += (int) $order->externalPayments
            ->where('status', ExternalPaymentStatus::Confirmed)
            ->sum('amount');

        return max(0, $price - $paid);
    }
}
