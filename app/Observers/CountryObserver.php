<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Country;
use Illuminate\Support\Facades\Cache;

/**
 * Flushes the `active_countries` cache whenever the Country table changes.
 *
 * The cache (5-min TTL) is read by {@see \App\Services\Auth\PhoneValidationService}
 * on every signup / phone-validation call. Without this observer, flipping a
 * country's `is_active` flag in admin tooling means the gate stays stale on
 * every app server until the TTL elapses (or someone runs `cache:clear`).
 * Backed by Redis (Predis), so `forget` here is effectively a cluster-wide
 * invalidation. (BE-NIDLO-COUNTRY-04)
 */
final class CountryObserver
{
    public function saved(Country $country): void
    {
        $this->flush();
    }

    public function deleted(Country $country): void
    {
        $this->flush();
    }

    private function flush(): void
    {
        Cache::forget('active_countries');
    }
}
