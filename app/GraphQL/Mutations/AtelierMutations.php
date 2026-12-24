<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\DefaultAtelierRole;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\AtelierRole;
use App\Models\Organization;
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

    /** Unknown and foreign ateliers answer the same way, so ids can't be probed. */
    private function memberAtelier(string $id): Organization
    {
        $atelier = Str::isUuid($id) ? Organization::query()->find($id) : null;
        if ($atelier === null || ! $atelier->hasMember($this->viewer())) {
            throw new Error(ResolveActiveContext::NO_ACCESS);
        }

        return $atelier;
    }
}
