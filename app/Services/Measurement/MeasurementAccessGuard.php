<?php

declare(strict_types=1);

namespace App\Services\Measurement;

use App\Models\Measurement;
use App\Models\Order;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Decides whether a designer is allowed to attach a given measurement to an
 * order context. Closes the hole where CreateInternalOrder + UpdateOrder
 * trusted the client-supplied `measurementId` without checking ownership.
 *
 * Three legitimate paths:
 *   1. The measurement belongs to the designer themselves (designer's own
 *      body vault - they're making something for their own body).
 *   2. The measurement belongs to the order's linked client (`client_id`)
 *      AND that client has shared their measurements with this designer
 *      by starting an order with them (see `clientSharesMeasurementsWith`).
 *      A designer linking an account to their own internal order does not
 *      unlock that person's measurement profiles.
 *   3. The measurement is parked against the order's `client_phone` as a
 *      pending (walk-in) row that will rebind to a future user at signup.
 *
 * Anything else is a smuggling attempt and the order mutation rejects
 * with a friendly error (S-13). Rejected attempts are NOT logged with
 * the offending row's owner_id - that would be an info-disclosure
 * footgun. (D-05)
 */
final readonly class MeasurementAccessGuard
{
    /**
     * @param  Order|array{client_id?: string|null, client_phone?: string|null}  $orderContext
     *                                                                                          Either a hydrated Order (UpdateOrder path) or the input
     *                                                                                          array being assembled for a fresh order (CreateInternalOrder
     *                                                                                          path before the row is persisted).
     */
    public function assertCanAttach(
        User $designer,
        ?string $measurementId,
        Order|array $orderContext,
    ): void {
        if ($measurementId === null || $measurementId === '') {
            return;
        }

        $measurement = Measurement::query()
            ->withTrashed()
            ->find($measurementId);

        if ($measurement === null) {
            throw ValidationException::withMessages([
                'measurementId' => ['That measurement could not be found.'],
            ]);
        }

        if ($this->belongsToDesigner($measurement, $designer)) {
            return;
        }

        if ($this->belongsToLinkedClient($measurement, $orderContext, $designer)) {
            return;
        }

        if ($this->matchesPendingPhone($measurement, $orderContext)) {
            return;
        }

        throw ValidationException::withMessages([
            'measurementId' => [
                "That measurement isn't yours to attach to this order.",
            ],
        ]);
    }

    /**
     * True when the client has shared their measurement profiles with the
     * designer: the client started at least one (non-internal) order with
     * them. Internal orders are created by the designer alone, so they
     * never count as the client's consent.
     */
    public function clientSharesMeasurementsWith(User $designer, string $clientId): bool
    {
        return Order::query()
            ->where('designer_id', $designer->id)
            ->where('client_id', $clientId)
            ->where('is_internal', false)
            ->exists();
    }

    private function belongsToDesigner(Measurement $measurement, User $designer): bool
    {
        return $measurement->user_id === $designer->id;
    }

    /**
     * @param  Order|array{client_id?: string|null}  $orderContext
     */
    private function belongsToLinkedClient(Measurement $measurement, Order|array $orderContext, User $designer): bool
    {
        $clientId = $orderContext instanceof Order
            ? $orderContext->client_id
            : ($orderContext['client_id'] ?? null);

        return $clientId !== null
            && $measurement->user_id === $clientId
            && $this->clientSharesMeasurementsWith($designer, $clientId);
    }

    /**
     * @param  Order|array{client_phone?: string|null}  $orderContext
     */
    private function matchesPendingPhone(Measurement $measurement, Order|array $orderContext): bool
    {
        if ($measurement->user_id !== null) {
            return false;
        }

        $phone = $orderContext instanceof Order
            ? $orderContext->client_phone
            : ($orderContext['client_phone'] ?? null);

        return $phone !== null
            && $phone !== ''
            && $measurement->pending_client_phone === $phone;
    }
}
