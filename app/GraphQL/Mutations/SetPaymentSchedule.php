<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\PaymentScheduleStage;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\PaymentScheduleItem;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Designer-only mutation that replaces an order's payment schedule.
 *
 * Validation invariants the resolver enforces (with explicit error
 * messages the FE surfaces to the user; framework-default messages
 * would leak GraphQL field paths into the UI):
 *
 *   1. Caller is the order's designer.
 *   2. confirmed_price must be set on the order - we can't compute a
 *      percent without a denominator.
 *   3. No successful Payment exists on the order. Once money has moved
 *      against the old schedule, mutating it would produce inconsistent
 *      paid-against-installment math; designer must refund first.
 *   4. Every item supplies exactly ONE of percentX100 / amountPesewas.
 *   5. Stages are unique within the schedule (the DB has a unique index
 *      on (order_id, stage); we surface a friendly error first).
 *   6. Resolved pesewa total across all items equals confirmed_price.
 *      Percent rows resolve to round((price * percentX100) / 10_000).
 *
 * An empty items[] is allowed and CLEARS the schedule, falling back to
 * the legacy 50/50 split inside Order::paymentSummary.
 */
final readonly class SetPaymentSchedule
{
    /**
     * @param  array{input: array{orderId: string, items: list<array{stage: string, percentX100?: ?int, amountPesewas?: ?int}>}}  $args
     */
    public function __invoke(mixed $root, array $args): Order
    {
        $input = $args['input'];
        $items = $input['items'];

        /** @var User $user */
        $user = Auth::user();
        $order = Order::with(['payments', 'paymentScheduleItems'])->findOrFail($input['orderId']);

        if ($order->designer_id !== $user->id) {
            throw ValidationException::withMessages([
                'orderId' => ['Only the designer can set the payment schedule.'],
            ]);
        }

        if ($order->confirmed_price === null) {
            throw ValidationException::withMessages([
                'orderId' => ['Set a confirmed price on the order before defining a payment schedule.'],
            ]);
        }

        $hasSuccessfulPayment = $order->payments
            ->contains(fn (\App\Models\Payment $p) => $p->status === PaymentStatus::Success);
        if ($hasSuccessfulPayment) {
            throw ValidationException::withMessages([
                'orderId' => ['Payment schedule is locked once a payment has been received. Refund the existing payment first to change terms.'],
            ]);
        }

        $confirmedPrice = (int) $order->confirmed_price;
        $seenStages = [];

        foreach ($items as $idx => $item) {
            $hasPercent = isset($item['percentX100']) && $item['percentX100'] !== null;
            $hasAmount = isset($item['amountPesewas']) && $item['amountPesewas'] !== null;

            if ($hasPercent === $hasAmount) {
                throw ValidationException::withMessages([
                    "items.$idx" => ['Each installment needs exactly one of a percentage or a fixed amount.'],
                ]);
            }

            $stage = PaymentScheduleStage::tryFrom($item['stage']);
            if ($stage === null) {
                throw ValidationException::withMessages([
                    "items.$idx.stage" => ['Unknown stage. Pick one of the production stages.'],
                ]);
            }

            if (isset($seenStages[$stage->value])) {
                throw ValidationException::withMessages([
                    "items.$idx.stage" => ['Only one installment per stage.'],
                ]);
            }
            $seenStages[$stage->value] = true;

            if ($hasPercent) {
                $percent = (int) $item['percentX100'];
                if ($percent <= 0 || $percent > 10_000) {
                    throw ValidationException::withMessages([
                        "items.$idx.percentX100" => ['Percentage must be greater than 0 and at most 100%.'],
                    ]);
                }
            } else {
                $amount = (int) $item['amountPesewas'];
                if ($amount <= 0 || $amount > $confirmedPrice) {
                    throw ValidationException::withMessages([
                        "items.$idx.amountPesewas" => ['Amount must be greater than 0 and at most the order price.'],
                    ]);
                }
            }
        }

        if (count($items) > 0) {
            $resolvedTotal = 0;
            foreach ($items as $item) {
                $resolvedTotal += isset($item['percentX100']) && $item['percentX100'] !== null
                    ? (int) round(($confirmedPrice * (int) $item['percentX100']) / 10_000)
                    : (int) ($item['amountPesewas'] ?? 0);
            }

            if ($resolvedTotal !== $confirmedPrice) {
                throw ValidationException::withMessages([
                    'items' => [sprintf(
                        'Installments must add up to the order price (%d pesewas). Current total: %d.',
                        $confirmedPrice,
                        $resolvedTotal,
                    )],
                ]);
            }
        }

        DB::transaction(function () use ($order, $items): void {
            $order->paymentScheduleItems()->delete();

            foreach ($items as $position => $item) {
                PaymentScheduleItem::create([
                    'order_id' => $order->id,
                    'stage' => $item['stage'],
                    'percent_x100' => $item['percentX100'] ?? null,
                    'amount_pesewas' => $item['amountPesewas'] ?? null,
                    'position' => $position,
                ]);
            }
        });

        return $order->fresh(['paymentScheduleItems', 'payments', 'externalPayments']) ?? $order;
    }
}
