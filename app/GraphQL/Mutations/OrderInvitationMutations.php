<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Order;
use App\Models\OrderInvitation;
use App\Models\Organization;
use App\Models\User;
use App\Services\Atelier\OrderAssignmentService;
use App\Services\Atelier\OrderInvitationService;
use Illuminate\Support\Facades\Auth;

final readonly class OrderInvitationMutations
{
    public function __construct(
        private OrderInvitationService $invitations,
        private OrderAssignmentService $assignments,
        private OrderAssignmentMutations $assignmentFields,
    ) {}

    /**
     * @param  array{orderId: string, contact: string, instructions: string}  $args
     * @return array<string, mixed>
     */
    public function invite(mixed $root, array $args): array
    {
        $result = $this->invitations->invite($args['orderId'], $this->viewer(), $args['contact'], $args['instructions']);

        return self::present($result['invitation'], OrderInvitationService::link($result['token']));
    }

    /**
     * What the invitee sees before accepting. No contact, price or client details.
     *
     * @param  array{token: string}  $args
     * @return array{inviterName: string, garment: string, instructions: string, atelierName: ?string}|null
     */
    public function preview(mixed $root, array $args): ?array
    {
        $invitation = $this->invitations->findUsable($args['token']);
        if ($invitation === null) {
            return null;
        }
        /** @var Order $order */
        $order = $invitation->order;
        /** @var User|null $inviter */
        $inviter = $invitation->inviter;
        $atelier = $order->organization_id !== null ? Organization::query()->find($order->organization_id) : null;

        return [
            'inviterName' => $inviter !== null ? OrderAssignmentService::nameOf($inviter) : 'A designer',
            'garment' => $this->invitations->garment($order),
            'instructions' => $invitation->instructions,
            'atelierName' => $atelier?->name,
        ];
    }

    /**
     * @param  array{token: string}  $args
     * @return array<string, mixed>
     */
    public function accept(mixed $root, array $args): array
    {
        $assignment = $this->invitations->accept($args['token'], $this->viewer());

        return $this->assignmentFields->present($assignment->load(['assignee.designerProfile', 'assigner.designerProfile', 'order']));
    }

    /**
     * @param  array{id: string}  $args
     */
    public function revoke(mixed $root, array $args): bool
    {
        $this->invitations->revoke($args['id'], $this->viewer());

        return true;
    }

    /**
     * Pending invites of an order, newest first, for whoever may put people on it.
     *
     * @return list<array<string, mixed>>|null
     */
    public function forOrder(Order $order): ?array
    {
        $viewer = Auth::user();
        if (! $viewer instanceof User || ! $this->assignments->canAssign($order, $viewer)) {
            return null;
        }

        return OrderInvitation::query()
            ->where('order_id', $order->id)
            ->pending()
            ->latest()
            ->get()
            ->map(fn (OrderInvitation $invitation): array => self::present($invitation, null))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private static function present(OrderInvitation $invitation, ?string $link): array
    {
        return [
            'id' => $invitation->id,
            'contact' => $invitation->contact,
            'instructions' => $invitation->instructions,
            'expiresAt' => $invitation->expires_at,
            'link' => $link,
        ];
    }

    private function viewer(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
