<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\AtelierPermission;
use App\Enums\FeatureKey;
use App\Enums\OrderStatus;
use App\GraphQL\Directives\FeatureDirective;
use App\Models\Order;
use App\Models\Organization;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use App\Services\Auth\PhoneValidationService;
use App\Services\Context\ActiveContext;
use App\Services\FeatureSwitches;
use App\Services\Measurement\MeasurementAccessGuard;
use App\Services\Order\OrderNotificationService;
use App\Services\Order\StageTemplateService;
use GraphQL\Error\Error;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class CreateInternalOrder
{
    public function __construct(
        private OrderNotificationService $notifications,
        private MeasurementAccessGuard $measurementAccess,
        private PhoneValidationService $phoneValidation,
        private StageTemplateService $stageTemplates,
        private AtelierService $ateliers,
        private FeatureSwitches $features,
    ) {}

    public const NO_PERMISSION = "You don't have permission to create orders for this atelier";

    /**
     * The atelier the order goes to when the viewer acts inside one. Members
     * whose role can create orders may, designer profile or not; the order's
     * designer is the atelier owner. Inside an atelier only the client's
     * contact is taken: picking an existing client or their measurements is
     * scoped to one designer's own clients.
     *
     * @param  array<string, mixed>  $input
     */
    private function atelierFor(User $user, array $input): ?Organization
    {
        $context = app()->bound(ActiveContext::class) ? app(ActiveContext::class) : null;
        if ($context?->atelier === null) {
            return null;
        }

        $atelier = $this->ateliers->forMember((string) $context->atelier->id, $user);
        if (! $this->features->isOn(FeatureKey::TeamProduction, $user, $atelier)) {
            throw new Error(FeatureDirective::UNAVAILABLE);
        }
        if (! $atelier->allows($user, AtelierPermission::CreateOrders)) {
            throw new Error(self::NO_PERMISSION);
        }
        if (! empty($input['clientId'])) {
            throw ValidationException::withMessages(['clientId' => ["Enter the client's phone or email."]]);
        }
        if (! empty($input['measurementId'])) {
            throw ValidationException::withMessages(['measurementId' => ["Add measurements from the order once it's created."]]);
        }

        return $atelier;
    }

    /**
     * @param  array{input: array{garmentType: string, clientId?: string, clientPhone?: string, clientName?: string, budgetMin: int, budgetMax: int, deadline: string, deadlineStart?: string, notes?: string, fabricTypes?: string[], additionalDetails?: string[], description?: string, referenceImages?: string[], measurementId?: string, blueprint?: array, clientRequestId?: string}}  $args
     */
    public function __invoke(mixed $root, array $args): Order
    {
        $input = $args['input'];
        /** @var User $user */
        $user = Auth::user();

        $atelier = $this->atelierFor($user, $input);
        if ($atelier === null && ! $user->isDesigner()) {
            throw ValidationException::withMessages([
                'authorization' => ['Only designers can create internal orders.'],
            ]);
        }
        $designerId = $atelier !== null ? (string) $atelier->owner_id : (string) $user->id;

        // Idempotency: if the client supplied a request id and we already
        // persisted an order for this designer with that id, return it
        // verbatim. Covers the 419/CSRF retryLink path + the mobile
        // double-tap path, both of which used to silently duplicate orders.
        $clientRequestId = ! empty($input['clientRequestId'])
            ? (string) $input['clientRequestId']
            : null;
        if ($clientRequestId !== null) {
            $existing = Order::query()
                ->where('designer_id', $designerId)
                ->where('client_request_id', $clientRequestId)
                ->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        // Resolve client: by explicit ID, by phone lookup, by email lookup,
        // or as a fully external walk-in (no link, just parked contact).
        $clientPhone = null;
        $clientEmail = null;
        $clientId = null;

        if (! empty($input['clientId'])) {
            // Linking by id is only for the designer's existing clients:
            // user ids are visible elsewhere (e.g. on reviews), so an
            // unrestricted lookup would hand out anyone's contact details.
            if (! Order::designerHasClient($user->id, (string) $input['clientId'])) {
                throw ValidationException::withMessages([
                    'clientId' => ['Pick a client from your client list, or enter their phone or email.'],
                ]);
            }
            $existingUser = User::find($input['clientId']);
            if ($existingUser) {
                $clientId = $existingUser->id;
                $clientPhone = $existingUser->phone;
                $clientEmail = $existingUser->email;
            }
        }

        if (! $clientId && ! empty($input['clientPhone'])) {
            $rawPhone = $input['clientPhone'];
            // Best-effort country context for a bare local number so a
            // designer who types "24XXXXXXXX" (no +233, no leading 0)
            // still resolves to the right E.164.
            $countryContext = $this->phoneValidation->detectCountry($rawPhone);
            $clientPhone = PhoneValidationService::normalize($rawPhone, $countryContext);

            // Reject anything that didn't normalise to a valid number for
            // an active country. Without this guard the order was parked
            // against a malformed phone that could NEVER match a real
            // user's phone, so the client could never claim it and never
            // got SMS - a silent dead end.
            if (! $this->phoneValidation->isValid($clientPhone)) {
                throw ValidationException::withMessages([
                    'clientPhone' => ['Enter the client\'s phone in full international format (e.g. +233 24 123 4567) so they can claim the order and receive SMS updates.'],
                ]);
            }

            $existingUser = User::where('phone', $clientPhone)->first();
            if ($existingUser) {
                // Link the account, but keep only the contact details the
                // designer typed: matching a phone must not reveal the
                // account's email.
                $clientId = $existingUser->id;
            }
        }

        if (! empty($input['clientEmail'])) {
            $rawEmail = trim((string) $input['clientEmail']);
            if ($rawEmail !== '') {
                if (filter_var($rawEmail, FILTER_VALIDATE_EMAIL) === false) {
                    throw ValidationException::withMessages([
                        'clientEmail' => ['Enter a valid email so the client can be reached (e.g. ama@example.com).'],
                    ]);
                }
                $clientEmail = mb_strtolower($rawEmail);

                if (! $clientId) {
                    // Case-insensitive lookup: a user who signed up as
                    // "Ama@Example.com" must still match a designer
                    // entering "ama@example.com" - Postgres is otherwise
                    // case-sensitive on equality.
                    $existingUser = User::whereRaw('LOWER(email) = ?', [$clientEmail])->first();
                    if ($existingUser) {
                        $clientId = $existingUser->id;
                    }
                }
            }
        }

        $clientNameRaw = isset($input['clientName']) ? trim((string) $input['clientName']) : '';
        $clientName = $clientNameRaw !== '' ? $clientNameRaw : null;

        // Build blueprint from garment type + optional extra fields
        $blueprint = array_merge(
            ['garment_type' => $input['garmentType']],
            $input['blueprint'] ?? [],
        );

        if (! empty($input['fabricTypes'])) {
            $blueprint['fabric_types'] = $input['fabricTypes'];
        }

        if (! empty($input['additionalDetails'])) {
            $blueprint['additional_details'] = $input['additionalDetails'];
        }

        if (! empty($input['description'])) {
            $blueprint['description'] = $input['description'];
        }

        if (! empty($input['referenceImages'])) {
            $blueprint['reference_images'] = $input['referenceImages'];
        }

        if (! empty($input['referenceImagePublicIds'])) {
            $blueprint['reference_image_public_ids'] = $input['referenceImagePublicIds'];
        }

        $deadline = Carbon::parse($input['deadline']);
        $rushThreshold = config('blueprint.validation.rush_threshold_days', 7);
        $isRush = now()->diffInDays($deadline) < $rushThreshold;

        $budgetMin = $input['budgetMin'];
        $budgetMax = $input['budgetMax'];

        if ($budgetMin > $budgetMax) {
            throw ValidationException::withMessages([
                'budgetMin' => ['Budget minimum cannot exceed budget maximum.'],
            ]);
        }

        $deadlineStart = ! empty($input['deadlineStart'])
            ? Carbon::parse($input['deadlineStart'])
            : null;

        $measurementId = $input['measurementId'] ?? null;

        // Ownership gate - closes the hole where a designer could
        // attach any measurement by UUID. Legitimate attachments:
        // own / linked-client / pending-phone-match. (A-01)
        $this->measurementAccess->assertCanAttach(
            $user,
            $measurementId,
            ['client_id' => $clientId, 'client_phone' => $clientPhone],
        );

        try {
            return DB::transaction(function () use ($user, $atelier, $designerId, $clientId, $clientPhone, $clientEmail, $clientName, $input, $blueprint, $deadline, $deadlineStart, $isRush, $budgetMin, $budgetMax, $measurementId, $clientRequestId) {
                $order = Order::create([
                    'client_id' => $clientId,
                    'designer_id' => $designerId,
                    'organization_id' => $atelier?->id,
                    'measurement_id' => $measurementId,
                    'client_phone' => $clientPhone,
                    'client_email' => $clientEmail,
                    'client_name' => $clientName,
                    'is_internal' => true,
                    'blueprint' => $blueprint,
                    'status' => OrderStatus::Confirmed->value,
                    'confirmed_price' => $budgetMax,
                    'budget_min' => $budgetMin,
                    'budget_max' => $budgetMax,
                    'deadline' => $deadline,
                    'deadline_start' => $deadlineStart,
                    'is_rush' => $isRush,
                    'notes' => $input['notes'] ?? null,
                    'client_request_id' => $clientRequestId,
                ]);

                // Create initial audit trail entry
                $order->updates()->create([
                    'from_status' => OrderStatus::Pending,
                    'to_status' => OrderStatus::Confirmed,
                    'notes' => 'Internal order created by designer.',
                    'updated_by' => $user->id,
                ]);
                $this->stageTemplates->attachDefault($order);

                // Send SMS notification if client phone is set
                $this->notifications->notifyOrderCreated($order);

                return $order;
            });
        } catch (QueryException $e) {
            // Concurrent same-id retry: the lookup above missed because the
            // sibling request hadn't committed yet, but the unique index
            // (designer_id, client_request_id) caught us on insert. Return
            // the now-committed sibling instead of leaking a 500.
            if ($clientRequestId !== null && $this->isUniqueViolation($e)) {
                $existing = Order::query()
                    ->where('designer_id', $designerId)
                    ->where('client_request_id', $clientRequestId)
                    ->first();
                if ($existing !== null) {
                    return $existing;
                }
            }
            throw $e;
        }
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        // 23505 is the Postgres SQLSTATE for unique_violation; '23000' is
        // MySQL's generic integrity-constraint state. Match both so the
        // dedupe path works in every environment we run tests in.
        $code = (string) $e->getCode();

        return $code === '23505' || $code === '23000';
    }
}
