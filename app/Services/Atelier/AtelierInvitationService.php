<?php

declare(strict_types=1);

namespace App\Services\Atelier;

use App\Enums\AtelierPermission;
use App\Enums\DefaultAtelierRole;
use App\Enums\NotificationType;
use App\Models\AtelierRole;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Auth\OtpService;
use App\Services\Notification\NotificationService;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Invites people into an atelier with a role. The token lives only in
 * the link: the database keeps its SHA-256 hash, so a leaked table
 * can't be turned into working links. An invite sent to a contact can
 * be used only by the account holding that email or phone.
 */
final readonly class AtelierInvitationService
{
    public const INVALID = 'This invite is no longer valid';

    public const NOT_FOR_YOU = 'This invite was sent to someone else';

    public const NO_PERMISSION = "You don't have permission to manage this atelier's members";

    private const VALID_DAYS = 7;

    public function __construct(
        private AtelierService $ateliers,
        private NotificationService $notifications,
        private OtpService $otp,
    ) {}

    /**
     * @return array{invitation: OrganizationInvitation, token: string}
     */
    public function invite(Organization $atelier, User $actor, string $roleId, ?string $contact): array
    {
        $this->ensureCanManage($atelier, $actor);

        $role = $atelier->roles()->whereKey($roleId)->first();
        if (! $role instanceof AtelierRole || $role->default_key === DefaultAtelierRole::Owner) {
            throw ValidationException::withMessages(['roleId' => ['Choose a role for this person.']]);
        }

        $contact = $this->normalizeContact($contact);
        $invitee = $contact !== null ? $this->userFor($contact) : null;
        if ($invitee !== null && $atelier->hasMember($invitee)) {
            throw ValidationException::withMessages(['contact' => ['This person is already in the atelier.']]);
        }

        $token = bin2hex(random_bytes(32));
        $invitation = OrganizationInvitation::query()->create([
            'organization_id' => $atelier->id,
            'atelier_role_id' => $role->id,
            'invited_by' => $actor->id,
            'contact' => $contact,
            'invitee_id' => $invitee?->id,
            'token_hash' => OrganizationInvitation::hashToken($token),
            'expires_at' => now()->addDays(self::VALID_DAYS),
        ]);

        $this->ateliers->log('atelier.member_invited', $actor, $atelier, [
            'invitation_id' => $invitation->id,
            'role' => $role->name,
            'contact' => $contact,
        ]);

        if ($invitee !== null) {
            $this->notifications->send(
                $invitee,
                NotificationType::AtelierInvite,
                "Join {$atelier->name} on Nidlo",
                "{$actor->first_name} invited you to join {$atelier->name} as {$role->name}.",
                ['organization_id' => $atelier->id],
                self::link($token),
            );
        }

        return ['invitation' => $invitation, 'token' => $token];
    }

    public function revoke(OrganizationInvitation $invitation, User $actor): OrganizationInvitation
    {
        /** @var Organization $atelier */
        $atelier = $invitation->organization;
        $this->ensureCanManage($atelier, $actor);

        if ($invitation->status() === 'pending') {
            $invitation->update(['revoked_at' => now()]);
            $this->ateliers->log('atelier.invite_revoked', $actor, $atelier, ['invitation_id' => $invitation->id]);
        }

        return $invitation;
    }

    /** A usable invite for this token, or null. */
    public function findUsable(string $token): ?OrganizationInvitation
    {
        $hash = OrganizationInvitation::hashToken($token);
        $invitation = OrganizationInvitation::query()->where('token_hash', $hash)->with(['organization', 'role'])->first();

        $usable = $invitation !== null
            && hash_equals($invitation->token_hash, $hash)
            && $invitation->status() === 'pending'
            && $invitation->organization !== null;

        return $usable ? $invitation : null;
    }

    public function accept(string $token, User $user): Organization
    {
        return DB::transaction(function () use ($token, $user): Organization {
            $found = $this->findUsable($token);
            $invitation = $found === null ? null : OrganizationInvitation::query()->lockForUpdate()->find($found->id);
            if ($invitation === null || $invitation->status() !== 'pending') {
                throw new Error(self::INVALID);
            }

            if (! $this->isFor($invitation, $user)) {
                throw new Error(self::NOT_FOR_YOU);
            }

            /** @var Organization $atelier */
            $atelier = $found->organization;
            if ($atelier->hasMember($user)) {
                throw new Error("You're already in this atelier");
            }

            OrganizationMember::query()->create([
                'organization_id' => $atelier->id,
                'user_id' => $user->id,
                'atelier_role_id' => $invitation->atelier_role_id,
                'joined_at' => now(),
            ]);
            $invitation->update(['used_at' => now(), 'used_by' => $user->id]);
            $this->ateliers->log('atelier.member_joined', $user, $atelier, ['invitation_id' => $invitation->id]);

            return $atelier;
        });
    }

    public function ensureCanManage(Organization $atelier, User $actor): void
    {
        if (! $atelier->allows($actor, AtelierPermission::ManageMembers)) {
            throw new Error(self::NO_PERMISSION);
        }
    }

    /** The frontend path that opens an invite. */
    public static function link(string $token): string
    {
        return '/join/'.$token;
    }

    private function isFor(OrganizationInvitation $invitation, User $user): bool
    {
        if ($invitation->invitee_id !== null) {
            return $invitation->invitee_id === $user->id;
        }
        if ($invitation->contact === null) {
            return true;
        }

        return str_contains($invitation->contact, '@')
            ? strtolower((string) $user->email) === $invitation->contact
            : $user->phone === $invitation->contact;
    }

    private function normalizeContact(?string $contact): ?string
    {
        $contact = trim((string) $contact);
        if ($contact === '') {
            return null;
        }

        if (str_contains($contact, '@')) {
            if (filter_var($contact, FILTER_VALIDATE_EMAIL) === false) {
                throw ValidationException::withMessages(['contact' => ['Enter a valid email or phone number.']]);
            }

            return strtolower($contact);
        }

        $phone = $this->otp->normalizePhone($contact);
        if (preg_match('/^\+\d{9,15}$/', $phone) !== 1) {
            throw ValidationException::withMessages(['contact' => ['Enter a valid email or phone number.']]);
        }

        return $phone;
    }

    private function userFor(string $contact): ?User
    {
        return str_contains($contact, '@')
            ? User::query()->where('email', $contact)->first()
            : User::query()->where('phone', $contact)->first();
    }
}
