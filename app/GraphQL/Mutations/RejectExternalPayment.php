<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\ExternalPayment;
use App\Services\Payment\ExternalPaymentService;

final readonly class RejectExternalPayment
{
    public function __construct(
        private ExternalPaymentService $service,
    ) {}

    public function __invoke(mixed $root, array $args): ExternalPayment
    {
        $user = auth()->user();
        $payment = ExternalPayment::findOrFail($args['externalPaymentId']);

        return $this->service->rejectPayment(
            payment: $payment,
            designer: $user,
            reason: $args['reason'] ?? null,
        );
    }
}
