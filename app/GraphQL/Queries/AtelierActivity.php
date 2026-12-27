<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Enums\AtelierPermission;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use GraphQL\Error\Error;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Read-only log of who changed roles, permissions and membership in an
 * atelier, built from the audit rows the atelier services already write.
 * Open to the owner and to members who manage members or roles.
 */
final readonly class AtelierActivity
{
    public const NO_PERMISSION = "You don't have permission to see this atelier's activity";

    private const LIMIT = 100;

    private const ACTIONS = [
        'member_role_changed',
        'role_created',
        'role_updated',
        'role_deleted',
        'order_permission_changed',
        'ownership_transferred',
        'member_invited',
        'member_joined',
        'member_removed',
        'member_left',
    ];

    public function __construct(private AtelierService $ateliers) {}

    /**
     * @param  array{atelierId: string}  $args
     * @return list<array<string, mixed>>
     */
    public function __invoke(mixed $root, array $args): array
    {
        /** @var User $viewer */
        $viewer = Auth::user();
        $atelier = $this->ateliers->forMember($args['atelierId'], $viewer);

        if (! $atelier->allows($viewer, AtelierPermission::ManageMembers)
            && ! $atelier->allows($viewer, AtelierPermission::ManageRoles)) {
            throw new Error(self::NO_PERMISSION);
        }

        $logs = AuditLog::query()
            ->where('subject_type', Organization::class)
            ->where('subject_id', $atelier->id)
            ->whereIn('action', array_map(fn (string $action): string => "atelier.{$action}", self::ACTIONS))
            ->with('actor')
            ->orderByDesc('created_at')
            ->limit(self::LIMIT)
            ->get();

        $members = User::query()
            ->whereKey($logs->map(fn (AuditLog $log): ?string => $this->memberId($log))->filter()->unique()->values())
            ->get()
            ->keyBy('id');

        return $logs->map(fn (AuditLog $log): array => $this->row($log, $members))->values()->all();
    }

    /**
     * @param  Collection<string, User>  $members
     * @return array<string, mixed>
     */
    private function row(AuditLog $log, Collection $members): array
    {
        /** @var array<string, mixed> $meta */
        $meta = $log->metadata ?? [];
        $action = substr($log->action, strlen('atelier.'));
        $memberId = $this->memberId($log);
        /** @var User|null $actor */
        $actor = $log->actor;

        return [
            'id' => $log->id,
            'action' => $action,
            'actorName' => $actor?->getAttribute('full_name'),
            'memberName' => $memberId !== null ? $members->get($memberId)?->getAttribute('full_name') : null,
            'oldRole' => $meta['before_name'] ?? null,
            'newRole' => $meta['after_name'] ?? ($action === 'member_invited' ? ($meta['role'] ?? null) : null),
            'roleName' => match ($action) {
                'role_created', 'role_deleted' => $meta['name'] ?? null,
                'role_updated' => $meta['after']['name'] ?? null,
                default => null,
            },
            'permission' => $action === 'order_permission_changed' ? ($meta['permission'] ?? null) : null,
            'allowed' => $action === 'order_permission_changed' ? ($meta['after'] ?? null) : null,
            'orderId' => $meta['order_id'] ?? null,
            'createdAt' => $log->created_at,
        ];
    }

    private function memberId(AuditLog $log): ?string
    {
        $meta = $log->metadata ?? [];
        $id = $log->action === 'atelier.ownership_transferred' ? ($meta['after'] ?? null) : ($meta['user_id'] ?? null);

        return is_string($id) ? $id : null;
    }
}
