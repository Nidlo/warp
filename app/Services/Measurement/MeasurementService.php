<?php

declare(strict_types=1);

namespace App\Services\Measurement;

use App\Models\Measurement;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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
     * Partial-update semantics: only the keys actually present in the input
     * are written. We use `array_key_exists` (not `isset` + `array_filter`)
     * so explicit nulls aren't silently dropped — that distinction matters
     * for any future nullable column. (BE-NIDLO-MEAS-04 / BE-H9)
     *
     * @param  array<string, mixed>  $attributes
     */
    public function update(Measurement $measurement, array $attributes): Measurement
    {
        $allowed = ['label', 'unit', 'data'];
        $changes = array_intersect_key($attributes, array_flip($allowed));

        // `data` and `label` map to NOT NULL columns — refuse explicit-null
        // writes outright rather than letting the DB throw a 500.
        foreach (['label', 'data'] as $required) {
            if (array_key_exists($required, $changes) && $changes[$required] === null) {
                throw ValidationException::withMessages([
                    $required => ["The {$required} field cannot be set to null."],
                ]);
            }
        }

        // Re-validate `data` whenever it's part of the patch (even partial).
        if (array_key_exists('data', $changes)) {
            $this->validateData($changes['data']);
        }

        if ($changes === []) {
            return $measurement;
        }

        $measurement->update($changes);
        $measurement->refresh();

        return $measurement;
    }

    /**
     * Soft-delete a measurement and purge the body-data PII.
     *
     * Right-to-be-forgotten path: body measurements ARE personal data. The
     * row stays so any orders that reference it via `measurement_id` keep
     * their FK link intact (orders use `nullOnDelete` so a hard-delete is
     * also safe, but soft-delete here preserves the audit trail of "a
     * measurement was attached" without exposing the actual numbers).
     * Wipe `data` to an empty object and `label` to a tombstone string
     * before soft-deleting — an admin reading the row directly sees no
     * PII. (BE-NIDLO-MEAS-07)
     */
    public function delete(Measurement $measurement): bool
    {
        // Wrap PII-wipe → soft-delete → reassign-default in a transaction
        // so a mid-flight failure can't leave the row in a half-purged
        // state (data wiped but row still active, or default-flag stranded
        // on the dying row). (B-LV-02)
        return DB::transaction(function () use ($measurement): bool {
            $wasDefault = $measurement->is_default;
            $userId = $measurement->user_id;

            $measurement->update([
                'data' => [],
                'label' => '[deleted]',
            ]);
            $measurement->delete();

            // Reassign default to the most recent profile if the deleted one was default
            if ($wasDefault) {
                $next = Measurement::where('user_id', $userId)
                    ->latest()
                    ->first();

                $next?->update(['is_default' => true]);
            }

            return true;
        });
    }

    /**
     * Set a measurement as the default for its user, unsetting any other.
     */
    public function setDefault(Measurement $measurement): Measurement
    {
        // Wrap unset-all + set-one in a transaction. If the second update
        // fails after the first succeeds, the user would lose ALL defaults
        // — silently. (B-LV-02)
        return DB::transaction(function () use ($measurement): Measurement {
            Measurement::where('user_id', $measurement->user_id)
                ->where('is_default', true)
                ->update(['is_default' => false]);

            $measurement->update(['is_default' => true]);
            $measurement->refresh();

            return $measurement;
        });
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
