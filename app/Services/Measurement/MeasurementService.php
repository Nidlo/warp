<?php

declare(strict_types=1);

namespace App\Services\Measurement;

use App\Models\Measurement;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class MeasurementService
{
    /**
     * Create a new measurement profile for a user.
     *
     * @param  array<string, mixed>  $data  Measurement body data (upper_body, lower_body, vertical)
     */
    public function create(User $user, string $label, string $unit, array $data, string $source = 'manual'): Measurement
    {
        $maxProfiles = config('blueprint.validation.max_measurement_profiles');

        if ($user->measurements()->count() >= $maxProfiles) {
            throw ValidationException::withMessages([
                'measurements' => ["You can save a maximum of {$maxProfiles} measurement profiles."],
            ]);
        }

        $this->validateData($data);

        $isFirst = $user->measurements()->count() === 0;

        return $user->measurements()->create([
            'label' => $label,
            'unit' => $unit,
            'data' => $data,
            'source' => $source,
            'is_default' => $isFirst,
        ]);
    }

    /**
     * Update an existing measurement profile.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function update(Measurement $measurement, array $attributes): Measurement
    {
        if (isset($attributes['data'])) {
            $this->validateData($attributes['data']);
        }

        $measurement->update(array_filter($attributes, fn ($v) => $v !== null));
        $measurement->refresh();

        return $measurement;
    }

    /**
     * Soft-delete a measurement. Reassign default if needed.
     */
    public function delete(Measurement $measurement): bool
    {
        $wasDefault = $measurement->is_default;
        $userId = $measurement->user_id;

        $measurement->delete();

        // Reassign default to the most recent profile if the deleted one was default
        if ($wasDefault) {
            $next = Measurement::where('user_id', $userId)
                ->latest()
                ->first();

            $next?->update(['is_default' => true]);
        }

        return true;
    }

    /**
     * Set a measurement as the default for its user, unsetting any other.
     */
    public function setDefault(Measurement $measurement): Measurement
    {
        // Unset all defaults for this user
        Measurement::where('user_id', $measurement->user_id)
            ->where('is_default', true)
            ->update(['is_default' => false]);

        $measurement->update(['is_default' => true]);
        $measurement->refresh();

        return $measurement;
    }

    /**
     * List all measurement profiles for a user.
     *
     * @return Collection<int, Measurement>
     */
    public function list(User $user): Collection
    {
        return $user->measurements()
            ->orderByDesc('is_default')
            ->latest()
            ->get();
    }

    /**
     * Validate the measurement data structure against config-defined fields.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function validateData(array $data): void
    {
        $fields = config('blueprint.measurement_fields');
        $errors = [];

        foreach ($data as $section => $values) {
            if (! isset($fields[$section])) {
                $errors["data.{$section}"] = ["Unknown measurement section: {$section}."];

                continue;
            }

            if (! is_array($values)) {
                $errors["data.{$section}"] = ["Measurement section '{$section}' must be an object."];

                continue;
            }

            $allowedFields = $fields[$section];

            foreach ($values as $field => $value) {
                if (! in_array($field, $allowedFields, true)) {
                    $errors["data.{$section}.{$field}"] = ["Unknown measurement field: {$field}."];

                    continue;
                }

                if ($value !== null && ! is_numeric($value)) {
                    $errors["data.{$section}.{$field}"] = ["Measurement value for {$field} must be numeric or null."];
                }

                if ($value !== null && (float) $value < 0) {
                    $errors["data.{$section}.{$field}"] = ["Measurement value for {$field} cannot be negative."];
                }
            }
        }

        if (count($errors) > 0) {
            throw ValidationException::withMessages($errors);
        }
    }
}
