<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use App\Services\Profile\SavedProfileService;
use Illuminate\Support\Facades\Auth;

/** Saving and removing a designer or an atelier. */
final readonly class SavedProfileMutations
{
    public function __construct(private SavedProfileService $saved) {}

    /**
     * @param  array{designerId: string, saved: bool}  $args
     */
    public function setDesigner(mixed $root, array $args): bool
    {
        /** @var User $user */
        $user = Auth::user();

        return $this->saved->setDesigner($user, $args['designerId'], $args['saved']);
    }

    /**
     * @param  array{atelierId: string, saved: bool}  $args
     */
    public function setAtelier(mixed $root, array $args): bool
    {
        /** @var User $user */
        $user = Auth::user();

        return $this->saved->setAtelier($user, $args['atelierId'], $args['saved']);
    }
}
