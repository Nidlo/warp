<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Measurement;
use App\Models\User;

/**
 * Filament-scoped policy. The application-side measurement access lives
 * in MeasurementAccessGuard (designer/client/pending logic); this gate
 * is purely for the admin panel - same shape as SpecializationPolicy /
 * BlueprintOptionPolicy. super-admin gets a Gate::before blanket
 * elsewhere; support / finance / moderator can read via user.view.
 *
 * Curating measurements (force-claim, edit-phone, delete) is super-admin
 * only because the row holds body-shape PII and an accidental wrong
 * force-claim hands one person's measurement to another account.
 */
class MeasurementPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can('user.view');
    }

    public function view(User $actor, Measurement $measurement): bool
    {
        return $actor->can('user.view');
    }

    public function create(User $actor): bool
    {
        // Measurements are seeded by the user (Body Vault) or by a
        // designer (walk-in capture) - never by admins via the panel.
        return false;
    }

    public function update(User $actor, Measurement $measurement): bool
    {
        return $actor->hasRole('super-admin');
    }

    public function delete(User $actor, Measurement $measurement): bool
    {
        return $actor->hasRole('super-admin');
    }
}
