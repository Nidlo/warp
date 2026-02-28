<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\ExternalPaymentMethod;
use App\Models\ExternalPayment;
use App\Models\Order;
use App\Services\Payment\ExternalPaymentService;

final readonly class RecordExternalPayment
{
    public function __construct(
        private ExternalPaymentService $service,
    ) {}

    public function __invoke(mixed $root, array $args): ExternalPayment
    {
        $input = $args['input'];
        $user = auth()->user();
        $order = Order::findOrFail($input['orderId']);

        return $this->service->recordPayment(
            order: $order,
            recorder: $user,
            amountInPesewas: (int) $input['amount'],
            method: ExternalPaymentMethod::from($input['method']),
            paidAt: $input['paidAt'],
            notes: $input['notes'] ?? null,
            proofImages: $input['proofImages'] ?? null,
        );
    }
}
