<?php

declare(strict_types=1);

namespace App\Services\Blueprint;

use App\Models\BlueprintGarmentField;
use App\Models\BlueprintOption;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class BlueprintValidator
{
    /**
     * Validate a full blueprint array against database records and config rules.
     *
     * @param  array<string, mixed>  $blueprint
     *
     * @throws ValidationException
     */
    public function validate(array $blueprint): void
    {
        $errors = [];

        $errors = array_merge($errors, $this->validateGarmentType($blueprint));
        $errors = array_merge($errors, $this->validateOccasion($blueprint));
        $errors = array_merge($errors, $this->validateDesignDetails($blueprint));
        $errors = array_merge($errors, $this->validateFabric($blueprint));
        $errors = array_merge($errors, $this->validateBudget($blueprint));
        $errors = array_merge($errors, $this->validateDeadline($blueprint));
        $errors = array_merge($errors, $this->validateReferenceImages($blueprint));
        $errors = array_merge($errors, $this->validateFreeText($blueprint));

        if (count($errors) > 0) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @return array<string, string[]>
     */
    private function validateGarmentType(array $blueprint): array
    {
        if (empty($blueprint['garment_type'])) {
            return ['garment_type' => ['Garment type is required.']];
        }

        $validValues = $this->getActiveValues('garment_type');

        // Allow "other" with custom text
        if ($blueprint['garment_type'] === 'other') {
            if (empty($blueprint['garment_type_other'])) {
                return ['garment_type_other' => ['Please specify the garment type.']];
            }

            return [];
        }

        if (! in_array($blueprint['garment_type'], $validValues, true)) {
            return ['garment_type' => ['Invalid garment type selected.']];
        }

        return [];
    }

    /**
     * @return array<string, string[]>
     */
    private function validateOccasion(array $blueprint): array
    {
        if (empty($blueprint['occasion'])) {
            return ['occasion' => ['Occasion is required.']];
        }

        $validValues = $this->getActiveValues('occasion');

        if (! in_array($blueprint['occasion'], $validValues, true)) {
            return ['occasion' => ['Invalid occasion selected.']];
        }

        return [];
    }

    /**
     * @return array<string, string[]>
     */
    private function validateDesignDetails(array $blueprint): array
    {
        $garmentType = $blueprint['garment_type'] ?? null;

        if (! $garmentType || $garmentType === 'other') {
            return [];
        }

        $designDetails = $blueprint['design_details'] ?? [];

        if (empty($designDetails) && empty($blueprint['additional_details']) && empty($blueprint['free_text'])) {
            return ['design_details' => ['At least one design detail is required.']];
        }

        // Validate each design field against allowed fields for this garment type
        $allowedGroups = BlueprintGarmentField::forGarment($garmentType)
            ->pluck('field_group')
            ->all();

        foreach ($designDetails as $fieldGroup => $value) {
            if ($fieldGroup === 'additional_detail') {
                // Multi-select: validate each value
                $validValues = $this->getActiveValues('additional_detail');
                if (is_array($value)) {
                    foreach ($value as $detail) {
                        if (! in_array($detail, $validValues, true)) {
                            $errors['design_details.additional_detail'] = ["Invalid additional detail: {$detail}."];
                        }
                    }
                }

                continue;
            }

            if (! in_array($fieldGroup, $allowedGroups, true)) {
                $errors["design_details.{$fieldGroup}"] = ["'{$fieldGroup}' is not a valid design field for this garment type."];

                continue;
            }

            $validValues = $this->getActiveValues($fieldGroup);

            if (! in_array($value, $validValues, true)) {
                $errors["design_details.{$fieldGroup}"] = ["Invalid value for {$fieldGroup}."];
            }
        }

        return $errors ?? [];
    }

    /**
     * @return array<string, string[]>
     */
    private function validateFabric(array $blueprint): array
    {
        $errors = [];

        if (empty($blueprint['fabric_type'])) {
            return ['fabric_type' => ['Fabric type is required.']];
        }

        if ($blueprint['fabric_type'] === 'other') {
            if (empty($blueprint['fabric_type_other'])) {
                $errors['fabric_type_other'] = ['Please specify the fabric type.'];
            }
        } else {
            $validValues = $this->getActiveValues('fabric_type');

            if (! in_array($blueprint['fabric_type'], $validValues, true)) {
                $errors['fabric_type'] = ['Invalid fabric type selected.'];
            }
        }

        $maxNotes = config('blueprint.validation.max_fabric_notes_length');
        if (! empty($blueprint['fabric_notes']) && mb_strlen($blueprint['fabric_notes']) > $maxNotes) {
            $errors['fabric_notes'] = ["Fabric notes cannot exceed {$maxNotes} characters."];
        }

        return $errors;
    }

    /**
     * @return array<string, string[]>
     */
    private function validateBudget(array $blueprint): array
    {
        $errors = [];
        $min = $blueprint['budget_min'] ?? null;
        $max = $blueprint['budget_max'] ?? null;

        if ($min === null || ! is_numeric($min) || (int) $min <= 0) {
            $errors['budget_min'] = ['Minimum budget is required and must be greater than zero.'];
        }

        if ($max === null || ! is_numeric($max) || (int) $max <= 0) {
            $errors['budget_max'] = ['Maximum budget is required and must be greater than zero.'];
        }

        if (empty($errors) && (int) $max < (int) $min) {
            $errors['budget_max'] = ['Maximum budget must be at least the minimum budget.'];
        }

        return $errors;
    }

    /**
     * @return array<string, string[]>
     */
    private function validateDeadline(array $blueprint): array
    {
        if (empty($blueprint['deadline'])) {
            return ['deadline' => ['Deadline is required.']];
        }

        try {
            $deadline = Carbon::parse($blueprint['deadline']);
        } catch (\Exception) {
            return ['deadline' => ['Invalid deadline date format.']];
        }

        $minDays = config('blueprint.validation.min_deadline_days');
        $minDate = now()->addDays($minDays)->startOfDay();

        if ($deadline->lt($minDate)) {
            return ['deadline' => ["Deadline must be at least {$minDays} days from today."]];
        }

        return [];
    }

    /**
     * @return array<string, string[]>
     */
    private function validateReferenceImages(array $blueprint): array
    {
        $images = $blueprint['reference_images'] ?? [];

        if (! is_array($images)) {
            return ['reference_images' => ['Reference images must be an array.']];
        }

        $max = config('blueprint.validation.max_reference_images');

        if (count($images) > $max) {
            return ['reference_images' => ["You can upload a maximum of {$max} reference images."]];
        }

        return [];
    }

    /**
     * @return array<string, string[]>
     */
    private function validateFreeText(array $blueprint): array
    {
        $errors = [];
        $maxFreeText = config('blueprint.validation.max_free_text_length');
        $maxNotes = config('blueprint.validation.max_notes_length');

        if (! empty($blueprint['free_text']) && mb_strlen($blueprint['free_text']) > $maxFreeText) {
            $errors['free_text'] = ["Free text description cannot exceed {$maxFreeText} characters."];
        }

        if (! empty($blueprint['notes']) && mb_strlen($blueprint['notes']) > $maxNotes) {
            $errors['notes'] = ["Notes cannot exceed {$maxNotes} characters."];
        }

        return $errors;
    }

    /**
     * Get active option values for a given category.
     *
     * @return string[]
     */
    private function getActiveValues(string $category): array
    {
        return BlueprintOption::active()
            ->category($category)
            ->pluck('value')
            ->all();
    }
}
