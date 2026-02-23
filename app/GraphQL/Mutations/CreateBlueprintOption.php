<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\BlueprintOption;
use Illuminate\Validation\ValidationException;

final readonly class CreateBlueprintOption
{
    /**
     * @param  array{category: string, value: string, label: string}  $args
     */
    public function __invoke(mixed $root, array $args): BlueprintOption
    {
        $category = trim($args['category']);
        $value = trim($args['value']);
        $label = trim($args['label']);

        if (mb_strlen($value) < 2 || mb_strlen($value) > 100) {
            throw ValidationException::withMessages([
                'value' => ['Option value must be between 2 and 100 characters.'],
            ]);
        }

        if (mb_strlen($label) < 2 || mb_strlen($label) > 150) {
            throw ValidationException::withMessages([
                'label' => ['Option label must be between 2 and 150 characters.'],
            ]);
        }

        $maxSortOrder = BlueprintOption::where('category', $category)->max('sort_order') ?? 0;

        return BlueprintOption::firstOrCreate(
            ['category' => $category, 'value' => $value],
            [
                'label' => $label,
                'is_active' => true,
                'sort_order' => $maxSortOrder + 1,
            ],
        );
    }
}
