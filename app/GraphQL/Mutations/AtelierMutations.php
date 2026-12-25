<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\DefaultAtelierRole;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\AtelierRole;
use App\Models\DesignerProfile;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use GraphQL\Error\Error;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

final readonly class AtelierMutations
{
    public function __construct(private AtelierService $ateliers) {}

    /**
     * @param  array{id: string}  $args
     */
    public function find(mixed $root, array $args): Organization
    {
        return $this->memberAtelier($args['id']);
    }

    /**
     * @param  array{input: array{name: string, description?: string|null, city?: string|null, countryCode?: string|null}}  $args
     */
    public function create(mixed $root, array $args): Organization
    {
        return $this->ateliers->create($this->viewer(), $args['input']);
    }

    /**
     * @param  array{id: string, input: array{name: string, description?: string|null, city?: string|null, countryCode?: string|null}}  $args
     */
    public function update(mixed $root, array $args): Organization
    {
        return $this->ateliers->update($this->memberAtelier($args['id']), $this->viewer(), $args['input']);
    }

    /**
     * @param  array{id: string, file: UploadedFile}  $args
     */
    public function logo(mixed $root, array $args): Organization
    {
        return $this->ateliers->updateLogo($this->memberAtelier($args['id']), $this->viewer(), $args['file']);
    }

    /**
     * @param  array{id: string, newOwnerId: string}  $args
     */
    public function transfer(mixed $root, array $args): Organization
    {
        $newOwner = Str::isUuid($args['newOwnerId']) ? User::query()->find($args['newOwnerId']) : null;
        if ($newOwner === null) {
            throw new Error('The new owner must already be a member of the atelier');
        }

        return $this->ateliers->transfer($this->memberAtelier($args['id']), $this->viewer(), $newOwner);
    }

    /**
     * @param  array{id: string}  $args
     */
    public function close(mixed $root, array $args): bool
    {
        $this->ateliers->close($this->memberAtelier($args['id']), $this->viewer());

        return true;
    }

    /**
     * @param  array{atelierId: string}  $args
     * @return list<AtelierRole>
     */
    public function roles(mixed $root, array $args): array
    {
        $order = array_flip(array_map(fn (DefaultAtelierRole $role): string => $role->value, DefaultAtelierRole::cases()));

        return $this->memberAtelier($args['atelierId'])->roles()->get()
            ->sortBy(fn (AtelierRole $role): string => $role->default_key !== null
                ? sprintf('0%02d', $order[$role->default_key->value])
                : '1'.mb_strtolower($role->name))
            ->values()
            ->all();
    }

    public function isDefaultRole(AtelierRole $role): bool
    {
        return $role->default_key !== null;
    }

    public function isOwner(Organization $atelier): bool
    {
        $viewer = Auth::user();

        return $viewer instanceof User && $atelier->isOwnedBy($viewer);
    }

    private function viewer(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }

    /**
     * @param  array{atelierId: string}  $args
     * @return list<array<string, mixed>>
     */
    public function members(mixed $root, array $args): array
    {
        $atelier = $this->memberAtelier($args['atelierId']);
        $viewer = $this->viewer();

        return $atelier->members()
            ->with(['user.designerProfile', 'atelierRole'])
            ->orderBy('joined_at')
            ->get()
            ->filter(fn (OrganizationMember $member): bool => $member->user instanceof User)
            ->sortBy(fn (OrganizationMember $member): int => $member->user_id === $atelier->owner_id ? 0 : 1)
            ->map(function (OrganizationMember $member) use ($atelier, $viewer): array {
                /** @var User $user */
                $user = $member->user;
                /** @var DesignerProfile|null $profile */
                $profile = $user->designerProfile;
                /** @var AtelierRole|null $role */
                $role = $member->atelierRole;

                return [
                    'userId' => $user->id,
                    'name' => $profile?->display_name ?? $user->first_name ?? 'Member',
                    'avatarUrl' => $user->avatar_url,
                    'roleId' => $role?->id,
                    'roleName' => $role?->name,
                    'isOwner' => $user->id === $atelier->owner_id,
                    'isYou' => $user->id === $viewer->id,
                    'joinedAt' => $member->joined_at,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Leaving also drops the atelier from the session, so the next page
     * opens in the member's own context instead of an access error.
     *
     * @param  array{atelierId: string}  $args
     */
    public function leave(mixed $root, array $args): bool
    {
        $atelier = $this->memberAtelier($args['atelierId']);
        $this->ateliers->leave($atelier, $this->viewer());

        $session = request()->hasSession() ? request()->session() : null;
        if ($session?->get(ResolveActiveContext::SESSION_KEY) === 'organization:'.$atelier->id) {
            $session->forget(ResolveActiveContext::SESSION_KEY);
        }

        return true;
    }

    /**
     * @param  array{atelierId: string, userId: string}  $args
     */
    public function removeMember(mixed $root, array $args): bool
    {
        $this->ateliers->removeMember($this->memberAtelier($args['atelierId']), $this->viewer(), $args['userId']);

        return true;
    }

    private function memberAtelier(string $id): Organization
    {
        return $this->ateliers->forMember($id, $this->viewer());
    }
}
