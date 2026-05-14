<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\BlueprintGarmentField;
use App\Models\BlueprintOption;

final class BlueprintOptions
{
    /**
     * @return array<string, mixed>
     */
    public function __invoke(): array
    {
        $options = BlueprintOption::approved()->ordered()->get();

        // Group options by category, each as {value, label}
        $grouped = $options->groupBy('category')->map(
            fn ($items) => $items->map(fn ($item) => [
                'value' => $item->value,
                'label' => $item->label,
            ])->values()->all()
        );

        // Build garment-to-field mapping from the database
        $garmentFields = BlueprintGarmentField::orderBy('sort_order')
            ->get()
            ->groupBy('garment_type')
            ->map(fn ($items) => $items->pluck('field_group')->all())
            ->all();

        // Design fields: all categories that are NOT garment_type, occasion, or fabric_type
        $topLevelCategories = ['garment_type', 'occasion', 'fabric_type'];
        $designFields = $grouped->except($topLevelCategories)->all();

        return [
            'garmentTypes' => $grouped->get('garment_type', []),
            'occasions' => $grouped->get('occasion', []),
            'designFields' => $designFields,
            'garmentFields' => $garmentFields,
            'fabricTypes' => $grouped->get('fabric_type', []),
            'measurementFields' => config('blueprint.measurement_fields'),
        ];
    }
}
