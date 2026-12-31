<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\DefaultAtelierRole;
use App\Enums\MemberAvailability;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\AtelierRole;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\OrderAssignment;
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
        $openWork = $this->openWork($atelier);

        return $atelier->members()
            ->with(['user.designerProfile', 'atelierRole'])
            ->orderBy('joined_at')
            ->get()
            ->filter(fn (OrganizationMember $member): bool => $member->user instanceof User)
            ->sortBy(fn (OrganizationMember $member): int => $member->user_id === $atelier->owner_id ? 0 : 1)
            ->map(fn (OrganizationMember $member): array => $this->row($member, $atelier, $viewer, $openWork))
            ->values()
            ->all();
    }

    /**
     * @param  array{atelierId: string, userId: string, skills: list<string>, availability: string, awayUntil?: mixed}  $args
     * @return array<string, mixed>
     */
    public function updateMember(mixed $root, array $args): array
    {
        $atelier = $this->memberAtelier($args['atelierId']);
        $viewer = $this->viewer();
        $member = $this->ateliers->updateMember($atelier, $viewer, $args['userId'], $args);
        $member->load(['user.designerProfile', 'atelierRole']);

        return $this->row($member, $atelier, $viewer, $this->openWork($atelier));
    }

    /**
     * Work still open per member on this atelier's orders.
     *
     * @return array<string, int>
     */
    private function openWork(Organization $atelier): array
    {
        return OrderAssignment::query()
            ->open()
            ->whereIn('order_id', Order::query()->where('organization_id', $atelier->id)->select('id'))
            ->with('order')
            ->get()
            ->filter(fn (OrderAssignment $assignment): bool => $assignment->isOpen())
            ->countBy('user_id')
            ->all();
    }

    /**
     * @param  array<string, int>  $openWork
     * @return array<string, mixed>
     */
    private function row(OrganizationMember $member, Organization $atelier, User $viewer, array $openWork): array
    {
        /** @var User $user */
        $user = $member->user;
        /** @var DesignerProfile|null $profile */
        $profile = $user->designerProfile;
        /** @var AtelierRole|null $role */
        $role = $member->atelierRole;
        $availability = $member->currentAvailability();

        return [
            'userId' => $user->id,
            'name' => $profile?->display_name ?? $user->first_name ?? 'Member',
            'avatarUrl' => $user->avatar_url,
            'roleId' => $role?->id,
            'roleName' => $role?->name,
            'isOwner' => $user->id === $atelier->owner_id,
            'isYou' => $user->id === $viewer->id,
            'joinedAt' => $member->joined_at,
            'skills' => array_values($member->skills ?? $profile?->specializations ?? []),
            'availability' => $availability->value,
            'awayUntil' => $availability === MemberAvailability::Away ? $member->away_until : null,
            'openWork' => $openWork[$user->id] ?? 0,
        ];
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
