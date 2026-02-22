<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Specialization;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class CreateSpecialization
{
    /**
     * @param  array{name: string}  $args
     */
    public function __invoke(mixed $root, array $args): Specialization
    {
        $name = trim($args['name']);

        if (Str::length($name) < 2 || Str::length($name) > 100) {
            throw ValidationException::withMessages([
                'name' => ['Specialization name must be between 2 and 100 characters.'],
            ]);
        }

        $slug = Str::slug($name);

        return Specialization::firstOrCreate(
            ['slug' => $slug],
            [
                'name' => $name,
                'is_default' => false,
                'is_quick_filter' => false,
            ]
        );
    }
}
