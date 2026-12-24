<?php

declare(strict_types=1);

namespace App\Services\Context;

use App\Enums\ContextKind;
use App\Enums\FeatureKey;
use App\Models\Organization;
use App\Models\User;
use App\Services\FeatureSwitches;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The one place that decides which contexts a user may act in: client
 * or designer when they hold that profile, and any atelier they own or
 * belong to while ateliers are switched on for it.
 */
class ActiveContextResolver
{
    public function __construct(private readonly FeatureSwitches $switches) {}

    /**
     * The context for a requested wire value. A missing or unheld
     * personal context falls back to the user's default; null means an
     * atelier context the user may not act in.
     */
    public function resolve(User $user, ?string $requested): ?ActiveContext
    {
        if ($requested !== null && str_starts_with($requested, ContextKind::Atelier->value.':')) {
            $atelier = $this->atelierFor($user, Str::after($requested, ':'));

            return $atelier !== null ? new ActiveContext(ContextKind::Atelier, $atelier) : null;
        }

        return match ($requested) {
            ContextKind::Client->value => $user->clientProfile !== null
                ? new ActiveContext(ContextKind::Client)
                : $this->defaultFor($user),
            ContextKind::Designer->value => $user->designerProfile !== null
                ? new ActiveContext(ContextKind::Designer)
                : $this->defaultFor($user),
            default => $this->defaultFor($user),
        };
    }

    /**
     * Every context the user may switch to, personal ones first.
     *
     * @return list<ActiveContext>
     */
    public function available(User $user): array
    {
        $contexts = [];
        if ($user->clientProfile !== null) {
            $contexts[] = new ActiveContext(ContextKind::Client);
        }
        if ($user->designerProfile !== null) {
            $contexts[] = new ActiveContext(ContextKind::Designer);
        }
        if ($contexts === []) {
            $contexts[] = $this->defaultFor($user);
        }

        $ateliers = $this->ateliersOf($user)->orderBy('name')->get();
        foreach ($ateliers as $atelier) {
            if ($this->switches->isOn(FeatureKey::Ateliers, $user, $atelier)) {
                $contexts[] = new ActiveContext(ContextKind::Atelier, $atelier);
            }
        }

        return $contexts;
    }

    private function atelierFor(User $user, string $id): ?Organization
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        $atelier = $this->ateliersOf($user)->whereKey($id)->first();

        return $atelier !== null && $this->switches->isOn(FeatureKey::Ateliers, $user, $atelier)
            ? $atelier
            : null;
    }

    /**
     * @return Builder<Organization>
     */
    private function ateliersOf(User $user): Builder
    {
        return Organization::query()->where(fn (Builder $query) => $query
            ->where('owner_id', $user->id)
            ->orWhereHas('members', fn (Builder $members) => $members->where('user_id', $user->id)));
    }

    private function defaultFor(User $user): ActiveContext
    {
        return new ActiveContext($user->designerProfile !== null ? ContextKind::Designer : ContextKind::Client);
    }
}
