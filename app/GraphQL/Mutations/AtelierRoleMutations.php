<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\AtelierRole;
use App\Models\Organization;
use App\Models\User;
use App\Services\Atelier\AtelierRoleService;
use App\Services\Atelier\AtelierService;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

final readonly class AtelierRoleMutations
{
    public function __construct(
        private AtelierService $ateliers,
        private AtelierRoleService $roles,
    ) {}

    /**
     * @param  array{atelierId: string, input: array{name: string, permissions: list<string>}}  $args
     */
    public function create(mixed $root, array $args): AtelierRole
    {
        $atelier = $this->ateliers->forMember($args['atelierId'], $this->viewer());

        return $this->roles->create($atelier, $this->viewer(), $args['input']);
    }

    /**
     * @param  array{id: string, input: array{name: string, permissions: list<string>}}  $args
     */
    public function update(mixed $root, array $args): AtelierRole
    {
        return $this->roles->update($this->role($args['id']), $this->viewer(), $args['input']);
    }

    /**
     * @param  array{id: string}  $args
     */
    public function delete(mixed $root, array $args): bool
    {
        $this->roles->delete($this->role($args['id']), $this->viewer());

        return true;
    }

    /**
     * @param  array{atelierId: string, userId: string, roleId: string}  $args
     */
    public function setMemberRole(mixed $root, array $args): bool
    {
        $atelier = $this->ateliers->forMember($args['atelierId'], $this->viewer());
        $this->roles->setMemberRole($atelier, $this->viewer(), $args['userId'], $args['roleId']);

        return true;
    }

    /**
     * @return list<string>
     */
    public function viewerPermissions(Organization $atelier): array
    {
        $viewer = Auth::user();

        return $viewer instanceof User ? $this->roles->permissionsOf($atelier, $viewer) : [];
    }

    private function role(string $id): AtelierRole
    {
        $role = Str::isUuid($id) ? AtelierRole::query()->find($id) : null;
        if ($role === null) {
            throw new Error(AtelierRoleService::ROLE_NOT_FOUND);
        }

        return $role;
    }

    private function viewer(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
