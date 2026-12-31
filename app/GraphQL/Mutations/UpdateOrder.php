<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderUpdate;
use App\Models\User;
use App\Services\Auth\PhoneValidationService;
use App\Services\Measurement\MeasurementAccessGuard;
use App\Services\Media\ImageKitService;
use App\Services\Order\OrderActivityService;
use App\Services\Order\OrderNotificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class UpdateOrder
{
    public function __construct(
        private OrderNotificationService $notifications,
        private MeasurementAccessGuard $measurementAccess,
        private ImageKitService $imageKit,
        private OrderActivityService $activities,
    ) {}

    /**
     * @param  array{input: array<string, mixed>}  $args
     */
    public function __invoke(mixed $root, array $args): Order
    {
        $input = $args['input'];

        /** @var User $user */
        $user = Auth::user();
        $order = Order::findOrFail($input['orderId']);

        // Authorization: must be a participant
        $isDesigner = $order->designer_id === $user->id;
        $isClient = $order->client_id !== null && $order->client_id === $user->id;

        if (! $isDesigner && ! $isClient) {
            throw ValidationException::withMessages([
                'orderId' => ['You are not authorized to edit this order.'],
            ]);
        }

        // Cannot edit terminal statuses
        $terminalStatuses = [OrderStatus::Delivered, OrderStatus::Cancelled, OrderStatus::Declined];
        if (in_array($order->status, $terminalStatuses, true)) {
            throw ValidationException::withMessages([
                'orderId' => ['Cannot edit an order that is '.$order->status->value.'.'],
            ]);
        }

        if (array_key_exists('confirmedPrice', $input) && $isClient && ! $isDesigner) {
            throw ValidationException::withMessages([
                'confirmedPrice' => [
                    'Only the designer can set the agreed price. Use proposeOrderPrice to suggest a change.',
                ],
            ]);
        }

        if ($isClient && ! $isDesigner) {
            $allowedForClient = ['orderId', 'notes'];
            $extraFields = array_diff(array_keys($input), $allowedForClient);
            if (count($extraFields) > 0) {
                throw ValidationException::withMessages([
                    'orderId' => ['As a client, you can only edit notes on this order.'],
                ]);
            }
        }

        $before = $this->activities->snapshot($order);
        $changes = [];

        // Blueprint fields
        $blueprint = $order->blueprint ?? [];

        if (array_key_exists('garmentType', $input)) {
            $old = $blueprint['garment_type'] ?? null;
            $blueprint['garment_type'] = $input['garmentType'];
            if ($old !== $input['garmentType']) {
                $changes[] = "Garment type changed to {$input['garmentType']}";
            }
        }

        if (array_key_exists('description', $input)) {
            $blueprint['description'] = $input['description'];
            $changes[] = 'Description updated';
        }

        if (array_key_exists('referenceImages', $input)) {
            $blueprint['reference_images'] = $input['referenceImages'];
            $changes[] = 'Reference images updated';
        }

        if (array_key_exists('referenceImagePublicIds', $input)) {
            $oldIds = (array) ($blueprint['reference_image_public_ids'] ?? []);
            $newIds = (array) ($input['referenceImagePublicIds'] ?? []);
            $blueprint['reference_image_public_ids'] = $newIds;

            // Best-effort cleanup: delete every publicId the client
            // dropped from the array. ImageKit failures are logged but
            // not re-raised - we'd rather leak one asset than block the
            // order edit (the leak is bounded; blocking the edit
            // strands the user with a half-saved order).
            $removed = array_values(array_diff($oldIds, $newIds));
            foreach ($removed as $publicId) {
                if (is_string($publicId) && $publicId !== '') {
                    $this->imageKit->delete($publicId);
                }
            }
        }

        if (array_key_exists('fabricTypes', $input)) {
            $blueprint['fabric_types'] = $input['fabricTypes'];
            $changes[] = 'Fabric types updated';
        }

        if (array_key_exists('additionalDetails', $input)) {
            $blueprint['additional_details'] = $input['additionalDetails'];
            $changes[] = 'Additional details updated';
        }

        $order->blueprint = $blueprint;

        // Budget fields
        if (array_key_exists('budgetMin', $input)) {
            $order->budget_min = $input['budgetMin'];
            $changes[] = 'Budget updated';
        }

        if (array_key_exists('budgetMax', $input)) {
            $order->budget_max = $input['budgetMax'];
            if (! in_array('Budget updated', $changes, true)) {
                $changes[] = 'Budget updated';
            }
        }

        $confirmedPriceChanged = false;
        $newConfirmedPricePesewas = null;
        if (array_key_exists('confirmedPrice', $input) && $isDesigner) {
            $newConfirmedPricePesewas = $input['confirmedPrice'] === null
                ? null
                : (int) $input['confirmedPrice'];
            if ($newConfirmedPricePesewas !== null && $newConfirmedPricePesewas <= 0) {
                throw ValidationException::withMessages([
                    'confirmedPrice' => ['Agreed price must be greater than zero.'],
                ]);
            }

            // Money already collected stays covered: the price may rise
            // (extra work) but never drop below what the client has paid.
            $alreadyPaid = (int) ($order->payment_summary['total_paid'] ?? 0);
            if ($alreadyPaid > 0
                && ($newConfirmedPricePesewas === null || $newConfirmedPricePesewas < $alreadyPaid)) {
                throw ValidationException::withMessages([
                    'confirmedPrice' => ['The agreed price can\'t be lower than what the client has already paid (GHS '
                        .number_format($alreadyPaid / 100, 2).').'],
                ]);
            }

            if ($newConfirmedPricePesewas !== $order->confirmed_price) {
                $order->confirmed_price = $newConfirmedPricePesewas;
                $changes[] = $newConfirmedPricePesewas === null
                    ? 'Agreed price cleared'
                    : 'Agreed price set to GHS '.number_format($newConfirmedPricePesewas / 100, 2);
                $confirmedPriceChanged = true;
            }
        }

        // Deadline fields
        if (array_key_exists('deadline', $input)) {
            $oldDeadline = $order->deadline?->toDateString();
            $order->deadline = Carbon::parse($input['deadline']);
            $newDeadline = $order->deadline->toDateString();
            if ($oldDeadline !== $newDeadline) {
                $changes[] = "Deadline changed from {$oldDeadline} to {$newDeadline}";
            }
        }

        if (array_key_exists('deadlineStart', $input)) {
            $order->deadline_start = $input['deadlineStart'] !== null
                ? Carbon::parse($input['deadlineStart'])
                : null;
            $changes[] = 'Estimated start date updated';
        }

        // Notes
        if (array_key_exists('notes', $input)) {
            $order->notes = $input['notes'];
            $changes[] = 'Notes updated';
        }

        // Measurement
        if (array_key_exists('measurementId', $input)) {
            // Ownership gate, same shape as CreateInternalOrder. The
            // candidate's legitimacy is evaluated against the
            // *post-update* client_id / client_phone if either is also
            // being changed in this mutation, since the caller is
            // attaching for the new state. (A-01)
            $effectiveClientId = array_key_exists('clientId', $input)
                ? $input['clientId']
                : $order->client_id;
            $effectiveClientPhone = array_key_exists('clientPhone', $input)
                ? $input['clientPhone']
                : $order->client_phone;
            $this->measurementAccess->assertCanAttach(
                $user,
                $input['measurementId'],
                [
                    'client_id' => $effectiveClientId,
                    'client_phone' => $effectiveClientPhone,
                ],
            );
            $order->measurement_id = $input['measurementId'];
            $changes[] = 'Measurement profile updated';
        }

        // Client linking: only to one of the designer's existing clients
        // (or unlinking), never to an arbitrary account id.
        if (array_key_exists('clientId', $input)) {
            if ($input['clientId'] !== null
                && ! Order::designerHasClient($user->id, (string) $input['clientId'])) {
                throw ValidationException::withMessages([
                    'clientId' => ['Pick a client from your client list, or enter their phone or email.'],
                ]);
            }
            $order->client_id = $input['clientId'];
            $changes[] = 'Client linked';
        }

        if (array_key_exists('clientName', $input)) {
            $order->client_name = $input['clientName'];
            $changes[] = 'Client name updated';
        }

        if (array_key_exists('clientPhone', $input)) {
            // Normalize-on-write so a designer who types `0241234567` and a
            // self-signup who registers `+233241234567` end up with matching
            // rows for the auto-link path. (BE-NIDLO-ORDER-08 / BE-M13)
            $normalizedPhone = $input['clientPhone'] !== null
                ? PhoneValidationService::normalize($input['clientPhone'])
                : null;
            $order->client_phone = $normalizedPhone;

            // Auto-link if phone matches an existing user
            if ($order->client_id === null && $normalizedPhone !== null) {
                $matchedUser = User::where('phone', $normalizedPhone)->first();
                if ($matchedUser !== null) {
                    $order->client_id = $matchedUser->id;
                    $changes[] = 'Client auto-linked by phone number';
                }
            }

            if (! in_array('Client auto-linked by phone number', $changes, true)) {
                $changes[] = 'Client phone updated';
            }
        }

        if (empty($changes)) {
            return $order;
        }

        $order->save();
        $this->activities->recordChanges($order, $user, $before);

        // Create audit trail
        OrderUpdate::create([
            'order_id' => $order->id,
            'updated_by' => $user->id,
            'from_status' => $order->status->value,
            'to_status' => $order->status->value,
            'notes' => implode('. ', $changes).'.',
        ]);

        // Notify the other party
        $this->notifications->notifyOrderEdited($order, $changes, $user);

        if ($confirmedPriceChanged && $newConfirmedPricePesewas !== null) {
            $this->notifications->notifyConfirmedPriceUpdated(
                $order,
                $user,
                $newConfirmedPricePesewas,
            );
        }

        return $order->fresh();
    }
}
