<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\FeatureKey;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\User;
use App\Services\Atelier\AtelierInvitationService;
use App\Services\Atelier\AtelierService;
use App\Services\FeatureSwitches;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

final readonly class AtelierInvitationMutations
{
    public function __construct(
        private AtelierService $ateliers,
        private AtelierInvitationService $invitations,
        private FeatureSwitches $features,
    ) {}

    /**
     * @param  array{atelierId: string}  $args
     * @return list<array<string, mixed>>
     */
    public function list(mixed $root, array $args): array
    {
        $atelier = $this->ateliers->forMember($args['atelierId'], $this->viewer());
        $this->invitations->ensureCanManage($atelier, $this->viewer());

        return OrganizationInvitation::query()
            ->where('organization_id', $atelier->id)
            ->with('role')
            ->latest()
            ->get()
            ->map(fn (OrganizationInvitation $invitation): array => $this->present($invitation))
            ->all();
    }

    /**
     * @param  array{token: string}  $args
     * @return array{atelierName: string, atelierLogoUrl: ?string, roleName: string}|null
     */
    public function preview(mixed $root, array $args): ?array
    {
        $invitation = $this->invitations->findUsable($args['token']);
        /** @var Organization|null $atelier */
        $atelier = $invitation?->organization;
        if ($invitation === null || $atelier === null || ! $this->features->isOn(FeatureKey::Ateliers, null, $atelier)) {
            return null;
        }

        return [
            'atelierName' => $atelier->name,
            'atelierLogoUrl' => $atelier->logo_url,
            'roleName' => (string) $invitation->role?->name,
        ];
    }

    /**
     * @param  array{atelierId: string, roleId: string, contact?: ?string}  $args
     * @return array{invitation: array<string, mixed>, link: string}
     */
    public function invite(mixed $root, array $args): array
    {
        $atelier = $this->ateliers->forMember($args['atelierId'], $this->viewer());
        $result = $this->invitations->invite($atelier, $this->viewer(), $args['roleId'], $args['contact'] ?? null);

        return [
            'invitation' => $this->present($result['invitation']),
            'link' => AtelierInvitationService::link($result['token']),
        ];
    }

    /**
     * @param  array{id: string}  $args
     * @return array<string, mixed>
     */
    public function revoke(mixed $root, array $args): array
    {
        $invitation = Str::isUuid($args['id']) ? OrganizationInvitation::query()->find($args['id']) : null;
        if ($invitation === null) {
            throw new Error(ResolveActiveContext::NO_ACCESS);
        }
        $this->ateliers->forMember($invitation->organization_id, $this->viewer());

        return $this->present($this->invitations->revoke($invitation, $this->viewer()));
    }

    /**
     * @param  array{token: string}  $args
     */
    public function accept(mixed $root, array $args): Organization
    {
        return $this->invitations->accept($args['token'], $this->viewer());
    }

    /** @return array<string, mixed> */
    private function present(OrganizationInvitation $invitation): array
    {
        return [
            'id' => $invitation->id,
            'contact' => $invitation->contact,
            'roleName' => (string) $invitation->role?->name,
            'status' => $invitation->status(),
            'createdAt' => $invitation->created_at,
            'expiresAt' => $invitation->expires_at,
        ];
    }

    private function viewer(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
