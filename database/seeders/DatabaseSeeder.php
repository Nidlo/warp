<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

/**
 * Every seeder called below MUST satisfy:
 *
 *   1. IDEMPOTENT - running `php artisan db:seed --force` N times converges
 *      to the same canonical state defined in code. No row count drift,
 *      no duplicate-key errors, no failed runs.
 *
 *   2. CANONICAL-CONVERGING - if a seed-list entry's secondary data (label,
 *      sort order, category, etc.) changes in code, re-seeding propagates
 *      that change to the existing row. Use `updateOrCreate` keyed by the
 *      stable unique column (name, slug, iso2, etc.). `firstOrCreate` only
 *      where secondary columns are append-only and you genuinely don't
 *      want code edits to overwrite admin-side changes (rare - prefer
 *      updateOrCreate and document the exception inline if not).
 *
 *   3. NEVER DESTRUCTIVE - no `truncate()`, no `delete()`, no `forceDelete()`,
 *      no `migrate:fresh`. Re-seeding a production DB must be a strict
 *      additive / corrective operation. Admin-managed data outside the
 *      seed list stays untouched.
 *
 *   4. NEVER DEMOTING - the role + permission seeders never strip a role
 *      from a user; the super-admin seeder never demotes an existing
 *      super-admin even if they aren't the one configured in env. Roles
 *      are additive; admin role removal happens via the admin UI with an
 *      audit trail, not via re-seed.
 *
 *   5. ENV-SAFE - reads runtime config via config() so values stay valid
 *      whether or not `config:cache` is built. Bypassing this via env()
 *      breaks every production deploy (config:cache stops .env from
 *      loading at runtime). See config/admin.php for the canonical pattern.
 *
 * Re-seed is a deploy-time tool to keep canonical reference data in sync
 * with the code that defines it. Treat the seed list as the source of
 * truth and admin-UI overrides as ephemeral.
 */
class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $this->call([
            CountrySeeder::class,
            SpecializationSeeder::class,
            CitySeeder::class,
            FashionInterestSeeder::class,
            BlueprintOptionSeeder::class,
            AdminRoleSeeder::class,
            InitialSuperAdminSeeder::class,
            PaymentSurchargeRateSeeder::class,
        ]);
    }
}
