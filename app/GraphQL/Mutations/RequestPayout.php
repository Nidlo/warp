<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Payout;
use App\Services\Payment\PayoutService;
use Illuminate\Validation\ValidationException;

final readonly class RequestPayout
{
    public function __construct(
        private PayoutService $payoutService,
    ) {}

    /**
     * @param  array{payoutId: string}  $args
     */
    public function __invoke(mixed $root, array $args): Payout
    {
        /** @var \App\Models\User $user */
        $user = auth()->user();

        $payout = Payout::findOrFail($args['payoutId']);

        // Only the designer of the order can retry their payout
        if ($payout->designer_id !== $user->id) {
            throw ValidationException::withMessages([
                'payoutId' => ['You are not authorized to retry this payout.'],
            ]);
        }

        if (! $payout->isFailed()) {
            throw ValidationException::withMessages([
                'payoutId' => ['Only failed payouts can be retried.'],
            ]);
        }

        return $this->payoutService->retryPayout($payout);
    }
}
