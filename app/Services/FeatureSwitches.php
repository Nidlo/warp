<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\FeatureKey;
use App\Models\Organization;
use App\Models\SystemSetting;
use App\Models\User;

/**
 * Answers whether a feature is on for a user or an atelier. A feature is
 * on when it is on for everyone, for that user, or for that atelier.
 * Every switch is off until an admin turns it on. All switches live in
 * one cached system setting, so a check costs no query once warm.
 */
class FeatureSwitches
{
    public const SETTING_KEY = 'feature_switches';

    public function isOn(FeatureKey $feature, ?User $user = null, ?Organization $organization = null): bool
    {
        $state = $this->state($feature);

        return $state['everyone']
            || ($user !== null && in_array($user->id, $state['users'], true))
            || ($organization !== null && in_array($organization->id, $state['organizations'], true));
    }

    /**
     * Keys of every feature that is on for the user, or for the atelier
     * when one is given.
     *
     * @return list<string>
     */
    public function enabledFor(?User $user, ?Organization $organization = null): array
    {
        return array_values(array_map(
            fn (FeatureKey $feature): string => $feature->value,
            array_filter(FeatureKey::cases(), fn (FeatureKey $feature): bool => $this->isOn($feature, $user, $organization)),
        ));
    }

    /**
     * @return array{everyone: bool, users: list<string>, organizations: list<string>}
     */
    public function state(FeatureKey $feature): array
    {
        $stored = SystemSetting::get(self::SETTING_KEY, [])[$feature->value] ?? [];

        return [
            'everyone' => (bool) ($stored['everyone'] ?? false),
            'users' => array_values(array_map('strval', $stored['users'] ?? [])),
            'organizations' => array_values(array_map('strval', $stored['organizations'] ?? [])),
        ];
    }

    /**
     * @param  list<string>  $userIds
     * @param  list<string>  $organizationIds
     */
    public function update(FeatureKey $feature, bool $everyone, array $userIds = [], array $organizationIds = []): void
    {
        $all = SystemSetting::get(self::SETTING_KEY, []);
        $all[$feature->value] = [
            'everyone' => $everyone,
            'users' => array_values(array_unique(array_map('strval', $userIds))),
            'organizations' => array_values(array_unique(array_map('strval', $organizationIds))),
        ];

        SystemSetting::put(self::SETTING_KEY, $all);
    }
}
