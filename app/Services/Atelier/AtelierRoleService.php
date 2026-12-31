<?php

declare(strict_types=1);

namespace App\Services\Atelier;

use App\Enums\AtelierPermission;
use App\Enums\DefaultAtelierRole;
use App\Models\AtelierRole;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\OrganizationMember;
use App\Models\User;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\DB;

/**
 * Custom roles of an atelier and the role each member holds. A member who
 * is not the owner can never hand out a permission they don't hold, and
 * nobody changes their own role, so these tools can't raise anyone above
 * the person using them.
 */
final readonly class AtelierRoleService
{
    public const NO_PERMISSION = "You don't have permission to manage this atelier's roles";

    public const DEFAULT_LOCKED = "Default roles can't be changed. Create a custom role instead.";

    public const NAME_TAKEN = 'A role with that name already exists';

    public const IN_USE = 'Give its members another role first';

    public const NOT_HELD = "You can't give a permission you don't have";

    public const OWN_ROLE = "You can't change your own role";

    public const ROLE_NOT_FOUND = 'Role not found';

    public function __construct(private AtelierService $ateliers) {}

    /**
     * @param  array{name: string, permissions: list<string>}  $input
     */
    public function create(Organization $atelier, User $actor, array $input): AtelierRole
    {
        $this->ensureCanManageRoles($atelier, $actor);
        [$name, $permissions] = $this->validated($atelier, $actor, $input);

        return DB::transaction(function () use ($atelier, $actor, $name, $permissions): AtelierRole {
            /** @var AtelierRole $role */
            $role = $atelier->roles()->create(['name' => $name, 'permissions' => $permissions]);
            $this->ateliers->log('atelier.role_created', $actor, $atelier, [
                'role_id' => $role->id,
                'name' => $name,
                'permissions' => $permissions,
            ]);

            return $role;
        });
    }

    /**
     * @param  array{name: string, permissions: list<string>}  $input
     */
    public function update(AtelierRole $role, User $actor, array $input): AtelierRole
    {
        $atelier = $this->atelierOf($role, $actor);
        $this->ensureCanManageRoles($atelier, $actor);
        $this->ensureCustom($role);
        [$name, $permissions] = $this->validated($atelier, $actor, $input, $role);

        return DB::transaction(function () use ($role, $atelier, $actor, $name, $permissions): AtelierRole {
            $before = ['name' => $role->name, 'permissions' => $role->permissions ?? []];
            $role->update(['name' => $name, 'permissions' => $permissions]);
            $this->ateliers->log('atelier.role_updated', $actor, $atelier, [
                'role_id' => $role->id,
                'before' => $before,
                'after' => ['name' => $name, 'permissions' => $permissions],
            ]);

            return $role;
        });
    }

    public function delete(AtelierRole $role, User $actor): void
    {
        $atelier = $this->atelierOf($role, $actor);
        $this->ensureCanManageRoles($atelier, $actor);
        $this->ensureCustom($role);

        $pendingInvite = OrganizationInvitation::query()
            ->where('atelier_role_id', $role->id)
            ->whereNull('used_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->exists();
        if ($pendingInvite || $role->members()->exists()) {
            throw new Error(self::IN_USE);
        }

        DB::transaction(function () use ($role, $atelier, $actor): void {
            $role->delete();
            $this->ateliers->log('atelier.role_deleted', $actor, $atelier, [
                'role_id' => $role->id,
                'name' => $role->name,
            ]);
        });
    }

    /** Give a member another role. Needs the manage-members permission. */
    public function setMemberRole(Organization $atelier, User $actor, string $userId, string $roleId): void
    {
        if (! $atelier->allows($actor, AtelierPermission::ManageMembers)) {
            throw new Error(AtelierInvitationService::NO_PERMISSION);
        }
        if ((string) $actor->id === $userId) {
            throw new Error(self::OWN_ROLE);
        }
        if ((string) $atelier->owner_id === $userId) {
            throw new Error("The owner's role can't be changed");
        }

        /** @var OrganizationMember|null $member */
        $member = $atelier->members()->where('user_id', $userId)->first();
        if ($member === null) {
            throw new Error('That person is not a member of this atelier');
        }

        /** @var AtelierRole|null $role */
        $role = $atelier->roles()->whereKey($roleId)->first();
        if ($role === null || $role->default_key === DefaultAtelierRole::Owner) {
            throw new Error(self::ROLE_NOT_FOUND);
        }
        $this->ensureHeld($atelier, $actor, $role->permissions ?? []);

        $before = $member->atelier_role_id;
        if ((string) $before === (string) $role->id) {
            return;
        }

        $beforeName = $before !== null ? $atelier->roles()->whereKey($before)->value('name') : null;

        DB::transaction(function () use ($atelier, $actor, $member, $role, $userId, $before, $beforeName): void {
            $member->update(['atelier_role_id' => $role->id]);
            $this->ateliers->log('atelier.member_role_changed', $actor, $atelier, [
                'user_id' => $userId,
                'before' => $before,
                'before_name' => $beforeName,
                'after' => $role->id,
                'after_name' => $role->name,
            ]);
        });
    }

    /**
     * Permission keys the user holds in the atelier; the owner holds all.
     *
     * @return list<string>
     */
    public function permissionsOf(Organization $atelier, User $user): array
    {
        return array_values(array_map(
            fn (AtelierPermission $permission): string => $permission->value,
            array_filter(AtelierPermission::cases(), fn (AtelierPermission $permission): bool => $atelier->allows($user, $permission)),
        ));
    }

    /** The role's atelier, answered like an unknown role for anyone outside it. */
    private function atelierOf(AtelierRole $role, User $actor): Organization
    {
        return $this->ateliers->forMember((string) $role->organization_id, $actor);
    }

    private function ensureCanManageRoles(Organization $atelier, User $actor): void
    {
        if (! $atelier->allows($actor, AtelierPermission::ManageRoles)) {
            throw new Error(self::NO_PERMISSION);
        }
    }

    private function ensureCustom(AtelierRole $role): void
    {
        if ($role->default_key !== null) {
            throw new Error(self::DEFAULT_LOCKED);
        }
    }

    /**
     * @param  list<string>  $permissions
     */
    private function ensureHeld(Organization $atelier, User $actor, array $permissions): void
    {
        if ($atelier->isOwnedBy($actor)) {
            return;
        }
        if (array_diff($permissions, $this->permissionsOf($atelier, $actor)) !== []) {
            throw new Error(self::NOT_HELD);
        }
    }

    /**
     * @param  array{name: string, permissions: list<string>}  $input
     * @return array{0: string, 1: list<string>}
     */
    private function validated(Organization $atelier, User $actor, array $input, ?AtelierRole $current = null): array
    {
        $name = trim($input['name']);
        $length = mb_strlen($name);
        if ($length < 2 || $length > 60) {
            throw new Error('Give the role a name of 2 to 60 characters');
        }

        $taken = $atelier->roles()
            ->when($current !== null, fn ($query) => $query->whereKeyNot($current?->id))
            ->pluck('name')
            ->contains(fn (string $existing): bool => mb_strtolower($existing) === mb_strtolower($name));
        if ($taken) {
            throw new Error(self::NAME_TAKEN);
        }

        $valid = array_map(fn (AtelierPermission $permission): string => $permission->value, AtelierPermission::cases());
        $permissions = array_values(array_unique($input['permissions']));
        if ($permissions === [] || array_diff($permissions, $valid) !== []) {
            throw new Error('Pick at least one permission from the list');
        }
        usort($permissions, fn (string $a, string $b): int => array_search($a, $valid, true) <=> array_search($b, $valid, true));

        $this->ensureHeld($atelier, $actor, $permissions);

        return [$name, $permissions];
    }
}
