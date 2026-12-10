<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Specialization;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class CreateSpecialization
{
    /**
     * @param  array{name: string}  $args
     */
    public function __invoke(mixed $_, array $args): Specialization
    {
        /** @var User $user */
        $user = Auth::user();

        if (! $user->isDesigner()) {
            throw ValidationException::withMessages([
                'authorization' => ['Only designers can add specializations.'],
            ]);
        }

        // 2 new specializations per user per day to prevent spam
        $rateLimiterKey = 'create-specialization:'.$user->id;
        if (RateLimiter::tooManyAttempts($rateLimiterKey, maxAttempts: 2)) {
            throw ValidationException::withMessages([
                'name' => ['You can only add 2 specializations per day.'],
            ]);
        }
        RateLimiter::hit($rateLimiterKey, decaySeconds: 86400);

        $name = trim($args['name']);

        if (Str::length($name) < 2 || Str::length($name) > 100) {
            throw ValidationException::withMessages([
                'name' => ['Specialization name must be between 2 and 100 characters.'],
            ]);
        }

        // Case-insensitive slug dedup prevents "Kaba", "kaba", "KABA" creating three rows
        $slug = Str::slug($name);

        // New user-suggested specializations land in the pending bucket -
        // they don't appear in default search filters until an admin
        // approves. (BE-NIDLO-LOOKUP-08)
        return Specialization::firstOrCreate(
            ['slug' => $slug],
            [
                'name' => $name,
                'is_default' => false,
                'is_quick_filter' => false,
                'is_pending' => true,
            ]
        );
    }
}
