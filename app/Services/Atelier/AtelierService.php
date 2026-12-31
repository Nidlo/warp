<?php

declare(strict_types=1);

namespace App\Services\Atelier;

use App\Enums\AtelierPermission;
use App\Enums\DefaultAtelierRole;
use App\Enums\MemberAvailability;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Specialization;
use App\Models\User;
use App\Services\Media\ImageKitService;
use App\Services\Media\MediaValidator;
use GraphQL\Error\Error;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Creates and manages ateliers. Ownership is checked here against the
 * owner column, not through the Gate, so a staff role never acts as the
 * owner of someone's atelier. Every change is written to the audit log.
 */
class AtelierService
{
    public const NEEDS_DESIGNER = 'Set up a designer profile to create an atelier';

    public const OWNER_ONLY = 'Only the atelier owner can do that';

    public function __construct(
        private readonly ImageKitService $imageKit,
        private readonly MediaValidator $mediaValidator,
    ) {}

    /**
     * @param  array{name: string, description?: string|null, city?: string|null, countryCode?: string|null}  $input
     */
    public function create(User $owner, array $input): Organization
    {
        if ($owner->designerProfile === null) {
            throw new Error(self::NEEDS_DESIGNER);
        }

        $attributes = $this->validated($input);

        return DB::transaction(function () use ($owner, $attributes): Organization {
            $atelier = Organization::create([...$attributes, 'owner_id' => $owner->id]);
            foreach (DefaultAtelierRole::cases() as $role) {
                $atelier->roles()->create([
                    'name' => $role->label(),
                    'permissions' => array_map(fn (AtelierPermission $permission): string => $permission->value, $role->permissions()),
                    'default_key' => $role,
                ]);
            }
            OrganizationMember::create([
                'organization_id' => $atelier->id,
                'user_id' => $owner->id,
                'atelier_role_id' => $atelier->defaultRole(DefaultAtelierRole::Owner)->id,
                'joined_at' => now(),
            ]);
            $this->log('atelier.created', $owner, $atelier, ['after' => $attributes]);

            return $atelier;
        });
    }

    /**
     * @param  array{name: string, description?: string|null, city?: string|null, countryCode?: string|null}  $input
     */
    public function update(Organization $atelier, User $actor, array $input): Organization
    {
        $this->ensureOwner($atelier, $actor);
        $attributes = $this->validated($input);
        $before = $atelier->only(array_keys($attributes));

        $atelier->update($attributes);
        $this->log('atelier.updated', $actor, $atelier, ['before' => $before, 'after' => $attributes]);

        return $atelier->refresh();
    }

    public function updateLogo(Organization $atelier, User $actor, UploadedFile $file): Organization
    {
        $this->ensureOwner($atelier, $actor);
        $this->mediaValidator->validateImage($file);

        $result = $this->imageKit->upload($file, 'ateliers');
        if ($atelier->logo_public_id !== null) {
            $this->imageKit->delete($atelier->logo_public_id);
        }

        $atelier->update(['logo_url' => $result['url'], 'logo_public_id' => $result['public_id']]);
        $this->log('atelier.logo_updated', $actor, $atelier, []);

        return $atelier->refresh();
    }

    public function transfer(Organization $atelier, User $actor, User $newOwner): Organization
    {
        $this->ensureOwner($atelier, $actor);

        if ($newOwner->is($actor)) {
            return $atelier;
        }
        if (! $atelier->members()->where('user_id', $newOwner->id)->exists()) {
            throw new Error('The new owner must already be a member of the atelier');
        }
        if ($newOwner->designerProfile === null) {
            throw new Error('The new owner needs a designer profile');
        }

        DB::transaction(function () use ($atelier, $actor, $newOwner): void {
            $atelier->update(['owner_id' => $newOwner->id]);
            $atelier->members()->where('user_id', $newOwner->id)
                ->update(['atelier_role_id' => $atelier->defaultRole(DefaultAtelierRole::Owner)->id]);
            $atelier->members()->where('user_id', $actor->id)
                ->update(['atelier_role_id' => $atelier->defaultRole(DefaultAtelierRole::Admin)->id]);
            $this->log('atelier.ownership_transferred', $actor, $atelier, ['before' => $actor->id, 'after' => $newOwner->id]);
        });

        return $atelier->refresh();
    }

    public const OWNER_CANNOT_LEAVE = 'Give the atelier to another member before you leave';

    public function leave(Organization $atelier, User $member): void
    {
        if ($atelier->isOwnedBy($member)) {
            throw new Error(self::OWNER_CANNOT_LEAVE);
        }

        $atelier->members()->where('user_id', $member->id)->delete();
        $this->log('atelier.member_left', $member, $atelier, ['user_id' => $member->id]);
    }

    /** Remove a member; the owner can't be removed. Needs the manage-members permission. */
    public function removeMember(Organization $atelier, User $actor, string $userId): void
    {
        if (! $atelier->allows($actor, AtelierPermission::ManageMembers)) {
            throw new Error(AtelierInvitationService::NO_PERMISSION);
        }
        if ((string) $atelier->owner_id === $userId) {
            throw new Error("The owner can't be removed");
        }

        $removed = $atelier->members()->where('user_id', $userId)->delete();
        if ($removed > 0) {
            $this->log('atelier.member_removed', $actor, $atelier, ['user_id' => $userId]);
        }
    }

    public const CANNOT_EDIT_MEMBER = "You don't have permission to change this member";

    public const NOT_A_MEMBER = "That person isn't in this atelier";

    public const UNKNOWN_SKILL = 'Pick skills from the list';

    public const AWAY_DATE = 'Pick a return date in the next year';

    public const MAX_SKILLS = 10;

    /**
     * Set a member's skills and availability. Members change their own;
     * the manage-members permission changes anyone's.
     *
     * @param  array{skills: list<string>, availability: string, awayUntil?: string|null}  $input
     */
    public function updateMember(Organization $atelier, User $actor, string $userId, array $input): OrganizationMember
    {
        if ($actor->id !== $userId && ! $atelier->allows($actor, AtelierPermission::ManageMembers)) {
            throw new Error(self::CANNOT_EDIT_MEMBER);
        }
        $member = Str::isUuid($userId) ? $atelier->members()->where('user_id', $userId)->first() : null;
        if ($member === null) {
            throw new Error(self::NOT_A_MEMBER);
        }

        $skills = array_values(array_unique(array_map('trim', $input['skills'])));
        $known = Specialization::query()->approved()->whereIn('slug', $skills)->count();
        if (count($skills) > self::MAX_SKILLS || $known !== count($skills)) {
            throw new Error(self::UNKNOWN_SKILL);
        }

        $availability = MemberAvailability::tryFrom($input['availability']) ?? throw new Error('Pick available, busy or away');
        $awayUntil = null;
        if ($availability === MemberAvailability::Away) {
            $date = isset($input['awayUntil']) ? Carbon::parse($input['awayUntil'])->startOfDay() : null;
            if ($date === null || $date->lt(today()->addDay()) || $date->gt(today()->addYear())) {
                throw new Error(self::AWAY_DATE);
            }
            $awayUntil = $date;
        }

        $member->update([
            'skills' => $skills === [] ? null : $skills,
            'availability' => $availability,
            'away_until' => $awayUntil,
        ]);
        $this->log('atelier.member_updated', $actor, $atelier, ['user_id' => $userId]);

        return $member;
    }

    public function close(Organization $atelier, User $actor): void
    {
        $this->ensureOwner($atelier, $actor);
        $atelier->delete();
        $this->log('atelier.closed', $actor, $atelier, []);
    }

    private function ensureOwner(Organization $atelier, User $actor): void
    {
        if (! $atelier->isOwnedBy($actor)) {
            throw new Error(self::OWNER_ONLY);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{name: string, description: string|null, city: string|null, country_code?: string}
     */
    private function validated(array $input): array
    {
        $data = Validator::make($input, [
            'name' => ['required', 'string', 'min:2', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'city' => ['nullable', 'string', 'max:100'],
            'countryCode' => ['nullable', 'string', Rule::exists('countries', 'iso2')->where('is_active', true)],
        ], [
            'countryCode.exists' => 'Pick a country Nidlo works in.',
        ])->validate();

        $attributes = [
            'name' => trim($data['name']),
            'description' => isset($data['description']) ? trim($data['description']) : null,
            'city' => isset($data['city']) ? trim($data['city']) : null,
        ];
        if (! empty($data['countryCode'])) {
            $attributes['country_code'] = $data['countryCode'];
        }

        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    /** Unknown and foreign ateliers answer the same way, so ids can't be probed. */
    public function forMember(string $id, User $viewer): Organization
    {
        $atelier = Str::isUuid($id) ? Organization::query()->find($id) : null;
        if ($atelier === null || ! $atelier->hasMember($viewer)) {
            throw new Error(ResolveActiveContext::NO_ACCESS);
        }

        return $atelier;
    }

    /** Record an atelier change in the audit log. */
    public function log(string $action, User $actor, Organization $atelier, array $metadata): void
    {
        AuditLog::create([
            'actor_id' => $actor->id,
            'action' => $action,
            'subject_type' => Organization::class,
            'subject_id' => $atelier->id,
            'metadata' => $metadata,
            'ip' => Request::ip(),
            'user_agent' => Request::userAgent(),
        ]);
    }
}
