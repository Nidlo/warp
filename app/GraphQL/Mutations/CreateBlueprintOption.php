<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\BlueprintOption;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class CreateBlueprintOption
{
    /**
     * 5 user-submitted blueprint options per user per day. Generous because
     * a single order can touch garment_type + fabric_type + occasion +
     * several design fields (neckline, additional_detail, ...) — but still
     * tight enough to keep junk submissions out of the admin moderation
     * queue. Matches the spirit of Specialization (2/day) but broader scope.
     */
    private const RATE_LIMIT_PER_DAY = 5;

    /**
     * @param  array{category: string, value: string, label: string}  $args
     */
    public function __invoke(mixed $root, array $args): BlueprintOption
    {
        /** @var User $user */
        $user = Auth::user();

        $category = trim($args['category']);
        $label = trim($args['label']);

        $this->assertCategoryAllowed($category);
        $this->assertLabelLength($label);
        $this->assertNotRateLimited($user);

        // Server-side slug derivation — the frontend hint in `value` is
        // accepted for back-compat but we always re-derive from `label` so
        // a malicious client can't smuggle in arbitrary identifiers. If
        // both forms collide on (category, value) the firstOrCreate dedupe
        // returns the existing row.
        $value = Str::slug($label, '_');
        if (mb_strlen($value) < 2 || mb_strlen($value) > 100) {
            throw ValidationException::withMessages([
                'label' => ['Please use letters and numbers — that name didn\'t produce a valid value.'],
            ]);
        }

        // Existing row in this (category, value) slot? Surface it unchanged
        // — the admin may have already approved + published it, or another
        // user may have submitted the same label moments before.
        $existing = BlueprintOption::query()
            ->where('category', $category)
            ->where('value', $value)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $maxSortOrder = BlueprintOption::query()
            ->where('category', $category)
            ->max('sort_order') ?? 0;

        $option = DB::transaction(fn () => BlueprintOption::create([
            'category' => $category,
            'value' => $value,
            'label' => $label,
            'is_active' => true,
            // User submissions land in the pending bucket. Admin reviews
            // via Filament and toggles is_pending=false to expose publicly.
            // (BE-NIDLO-LOOKUP-08 — same gate as Specialization/City.)
            'is_pending' => true,
            'is_default' => false,
            'created_by_user_id' => $user->id,
            'sort_order' => $maxSortOrder + 1,
        ]));

        RateLimiter::hit($this->rateLimitKey($user), decaySeconds: 86_400);

        return $option;
    }

    /**
     * Whitelist of categories users can extend. Mirrors the seeded
     * categories in BlueprintOptionSeeder — admin can introduce new
     * categories via Filament without code changes (they then become
     * user-extensible too, since whitelisting is by-presence in the DB).
     */
    private function assertCategoryAllowed(string $category): void
    {
        $allowed = BlueprintOption::query()
            ->select('category')
            ->distinct()
            ->pluck('category')
            ->all();

        if (! in_array($category, $allowed, true)) {
            throw ValidationException::withMessages([
                'category' => ["{$category} isn't a known option category."],
            ]);
        }
    }

    private function assertLabelLength(string $label): void
    {
        if (mb_strlen($label) < 2 || mb_strlen($label) > 150) {
            throw ValidationException::withMessages([
                'label' => ['Option name must be between 2 and 150 characters.'],
            ]);
        }
    }

    private function assertNotRateLimited(User $user): void
    {
        if (RateLimiter::tooManyAttempts($this->rateLimitKey($user), maxAttempts: self::RATE_LIMIT_PER_DAY)) {
            throw ValidationException::withMessages([
                'label' => [sprintf(
                    'You can suggest at most %d new options per day. Try again tomorrow.',
                    self::RATE_LIMIT_PER_DAY,
                )],
            ]);
        }
    }

    private function rateLimitKey(User $user): string
    {
        return 'create-blueprint-option:'.$user->id;
    }
}
