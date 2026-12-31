<?php

declare(strict_types=1);

namespace App\Services\Atelier;

use App\Enums\FeatureKey;
use App\Enums\NotificationType;
use App\Models\Order;
use App\Models\OrderAssignment;
use App\Models\OrderInvitation;
use App\Models\Organization;
use App\Models\User;
use App\Services\FeatureSwitches;
use App\Services\Notification\NotificationService;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Brings a designer from outside onto one order for one task. The invite
 * follows the atelier invite token rules, but it must name the person it
 * is for, and accepting it opens that order only, through an assignment.
 */
final readonly class OrderInvitationService
{
    public const INVALID = 'This invite is no longer valid';

    public const NOT_FOR_YOU = 'This invite was sent to someone else';

    public const ALREADY_MEMBER = 'This person is already in the atelier. Assign them instead.';

    private const VALID_DAYS = 7;

    public function __construct(
        private OrderAssignmentService $assignments,
        private AtelierService $ateliers,
        private InviteContact $contacts,
        private NotificationService $notifications,
        private FeatureSwitches $features,
    ) {}

    /**
     * @return array{invitation: OrderInvitation, token: string}
     */
    public function invite(string $orderId, User $actor, string $contact, string $instructions): array
    {
        [$order, $atelier] = $this->assignments->authorize($orderId, $actor);

        $contact = $this->contacts->normalize($contact);
        if ($contact === null) {
            throw ValidationException::withMessages(['contact' => ['Enter the email or phone number of the person you are inviting.']]);
        }

        $invitee = $this->contacts->userFor($contact);
        if ($invitee !== null) {
            $this->ensureCanJoin($order, $atelier, $invitee);
        }

        $token = bin2hex(random_bytes(32));
        $invitation = OrderInvitation::query()->create([
            'order_id' => $order->id,
            'invited_by' => $actor->id,
            'contact' => $contact,
            'invitee_id' => $invitee?->id,
            'instructions' => trim($instructions),
            'token_hash' => OrderInvitation::hashToken($token),
            'expires_at' => now()->addDays(self::VALID_DAYS),
        ]);

        if ($atelier !== null) {
            $this->ateliers->log('atelier.collaborator_invited', $actor, $atelier, [
                'order_id' => $order->id,
                'invitation_id' => $invitation->id,
                'contact' => $contact,
            ]);
        }

        if ($invitee !== null) {
            $from = $atelier !== null ? $atelier->name : OrderAssignmentService::nameOf($actor);
            $this->notifications->send(
                $invitee,
                NotificationType::OrderInvite,
                "Work on an order with {$from}",
                OrderAssignmentService::nameOf($actor)." asked you to help on {$this->garment($order)}: {$invitation->instructions}",
                ['order_id' => $order->id],
                self::link($token),
            );
        }

        return ['invitation' => $invitation, 'token' => $token];
    }

    /** A usable invite for this token on an open order with team production on, or null. */
    public function findUsable(string $token): ?OrderInvitation
    {
        $hash = OrderInvitation::hashToken($token);
        $invitation = OrderInvitation::query()->where('token_hash', $hash)->with(['order', 'inviter.designerProfile'])->first();

        $usable = $invitation !== null
            && hash_equals($invitation->token_hash, $hash)
            && $invitation->status() === 'pending'
            && $invitation->order !== null
            && ! in_array($invitation->order->status, OrderAssignmentService::CLOSED_STATUSES, true);
        if (! $usable) {
            return null;
        }

        $atelier = $invitation->order->organization_id !== null
            ? Organization::query()->find($invitation->order->organization_id)
            : null;

        return $this->features->isOn(FeatureKey::TeamProduction, $invitation->inviter, $atelier) ? $invitation : null;
    }

    public function accept(string $token, User $user): OrderAssignment
    {
        $found = $this->findUsable($token);
        if ($found === null) {
            throw new Error(self::INVALID);
        }
        if (! $this->contacts->isFor($found->invitee_id, $found->contact, $user)) {
            throw new Error(self::NOT_FOR_YOU);
        }
        /** @var Order $order */
        $order = $found->order;
        $atelier = $order->organization_id !== null ? Organization::query()->find($order->organization_id) : null;
        $this->ensureCanJoin($order, $atelier, $user->loadMissing('designerProfile'));

        return DB::transaction(function () use ($found, $order, $atelier, $user): OrderAssignment {
            Order::query()->whereKey($order->id)->lockForUpdate()->first();
            $invitation = OrderInvitation::query()->lockForUpdate()->find($found->id);
            if ($invitation === null || $invitation->status() !== 'pending') {
                throw new Error(self::INVALID);
            }
            if ($order->assignments()->open()->where('user_id', $user->id)->exists()) {
                throw new Error("You're already on this order");
            }

            $assignment = $order->assignments()->create([
                'user_id' => $user->id,
                'assigned_by' => $invitation->invited_by,
                'instructions' => $invitation->instructions,
            ]);
            $invitation->update(['used_at' => now(), 'used_by' => $user->id]);

            if ($atelier !== null) {
                $this->ateliers->log('atelier.collaborator_joined', $user, $atelier, [
                    'order_id' => $order->id,
                    'invitation_id' => $invitation->id,
                ]);
            }

            return $assignment;
        });
    }

    public function revoke(string $invitationId, User $actor): void
    {
        $invitation = Str::isUuid($invitationId) ? OrderInvitation::query()->find($invitationId) : null;
        if ($invitation === null) {
            throw new Error(OrderAssignmentService::NOT_FOUND);
        }
        [, $atelier] = $this->assignments->authorize($invitation->order_id, $actor);

        if ($invitation->status() === 'pending') {
            $invitation->update(['revoked_at' => now()]);
            if ($atelier !== null) {
                $this->ateliers->log('atelier.collaborator_invite_revoked', $actor, $atelier, [
                    'order_id' => $invitation->order_id,
                    'invitation_id' => $invitation->id,
                ]);
            }
        }
    }

    /** The frontend path that opens an order invite. */
    public static function link(string $token): string
    {
        return '/work/'.$token;
    }

    public function garment(Order $order): string
    {
        return str_replace('_', ' ', (string) ($order->blueprint['garment_type'] ?? 'an order'));
    }

    private function ensureCanJoin(Order $order, ?Organization $atelier, User $user): void
    {
        if ($atelier !== null && $atelier->hasMember($user)) {
            throw new Error(self::ALREADY_MEMBER);
        }
        if ($order->designer_id === $user->id || $order->client_id === $user->id) {
            throw new Error(OrderAssignmentService::nameOf($user).' already has this order');
        }
        $this->assignments->ensureCanTakeWork($user);
        if ($order->assignments()->open()->where('user_id', $user->id)->exists()) {
            throw new Error(OrderAssignmentService::nameOf($user).' already has this order');
        }
    }
}
