<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Models\VerificationDocument;

/**
 * Gates Filament admin access to KYC documents via Spatie permissions
 * (`verification.view` / `verification.approve` / `verification.reject`).
 * super-admin gets a blanket pass via `Gate::before` in AppServiceProvider.
 */
class VerificationDocumentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('verification.view');
    }

    public function view(User $user, VerificationDocument $document): bool
    {
        return $user->can('verification.view');
    }

    public function approve(User $user, VerificationDocument $document): bool
    {
        return $user->can('verification.approve');
    }

    public function reject(User $user, VerificationDocument $document): bool
    {
        return $user->can('verification.reject');
    }

    public function update(User $user, VerificationDocument $document): bool
    {
        return $user->can('verification.approve') || $user->can('verification.reject');
    }

    public function delete(User $user, VerificationDocument $document): bool
    {
        // Hard delete is super-admin only (Gate::before handles it).
        return false;
    }

    public function forceDelete(User $user, VerificationDocument $document): bool
    {
        return false;
    }

    public function restore(User $user, VerificationDocument $document): bool
    {
        return false;
    }

    public function create(User $user): bool
    {
        // Documents are uploaded by designers via the PWA — admins never create them here.
        return false;
    }
}
