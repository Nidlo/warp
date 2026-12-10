<?php

declare(strict_types=1);

namespace App\Services\Measurement;

use App\Events\PendingMeasurementCreated;
use App\Models\Measurement;
use App\Models\MeasurementSnapshot;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class MeasurementService
{
    /**
     * Per-field rescan thresholds, in canonical mm. Below `auto` the new
     * value silently replaces the old one (a 1cm waist drift between
     * two same-day scans is noise, not a body change). Between `auto`
     * and `reject` the change is real enough to warrant a confirm
     * prompt. ≥ `reject` is almost always an AI failure (occluded
     * landmark, body moved between front/side photo) and the user is
     * asked to re-scan rather than accept it. Numbers come from the
     * brief: 0.5″ ≈ 12.7mm and 2″ ≈ 50.8mm.
     */
    public const RESCAN_AUTO_THRESHOLD_MM = 13;

    public const RESCAN_REJECT_THRESHOLD_MM = 51;

    public const TIER_AUTO = 'auto';

    public const TIER_PROMPT = 'prompt';

    public const TIER_REJECT = 'reject';

    public function __construct(
        private UnitConverter $converter,
        private MeasurementPhotoStorage $photoStorage,
    ) {}

    /**
     * Create a new measurement profile for a user.
     *
     * Writes both the legacy `data` (cm/inches per profile) and the canonical
     * `data_mm` (integer mm) shapes. For AI-sourced rows, captures the AI
     * extraction as `ai_baseline_mm` - a frozen snapshot used by S2's diff
     * UI and by S3's manual-override tracking. (BE-NIDLO-MEAS-S1B)
     *
     * `$landmarks` (S2.5b) carries the user-corrected MediaPipe landmark
     * positions when the AI flow exposed the editable overlay. Shape:
     * `{<name>: {x, y, visibility}}` with normalised 0-1 coords. Persists
     * as-is into `landmarks_normalized`; null when the row is manual or
     * the user didn't touch the overlay.
     *
     * `$photoUrl` + `$photoPublicId` + `$photoDisk` (S2.5c) - the
     * disk-agnostic photo reference produced by `MeasurementPhotoStorage`.
     * `photo_disk` records WHICH driver wrote the asset (local /
     * imagekit / s3) so the read-time `photoUrl` resolver can build the
     * right URL and the right-to-be-forgotten delete path can clean up
     * via the matching driver.
     *
     * @param  array<string, mixed>  $data  Measurement body data (upper_body, lower_body, vertical)
     * @param  array<string, array<string, float>>|null  $landmarks
     */
    public function create(
        User $user,
        string $label,
        string $unit,
        array $data,
        string $source = 'manual',
        ?array $landmarks = null,
        ?string $photoUrl = null,
        ?string $photoPublicId = null,
        ?string $photoDisk = null,
    ): Measurement {
        $maxProfiles = config('blueprint.validation.max_measurement_profiles');

        if ($user->measurements()->count() >= $maxProfiles) {
            throw ValidationException::withMessages([
                'measurements' => ["You can save a maximum of {$maxProfiles} measurement profiles."],
            ]);
        }

        $this->validateData($data);
        $this->validateUnit($unit);
        $this->validateLandmarks($landmarks);

        $isFirst = $user->measurements()->count() === 0;
        $dataMm = $this->converter->payloadToMm($data, $unit);
        $isAi = $source === 'ai_photo';

        // ai_baseline_mm is server-set only (B-LV-05) - assigned via property
        // accessor after fillable-only create() so a malicious client can't
        // forge a fake baseline by including it in a CreateMeasurementInput.
        // photo_disk defaults to 'local' on rows that DO have a public_id
        // but didn't pass an explicit disk - covers callers (and tests)
        // that pre-date the disk column. Rows without any photo stay null.
        $resolvedDisk = $photoDisk
            ?? ($photoPublicId ? 'local' : null);

        return DB::transaction(function () use ($user, $label, $dataMm, $source, $isFirst, $isAi, $landmarks, $photoUrl, $photoPublicId, $resolvedDisk): Measurement {
            $measurement = $user->measurements()->create([
                'label' => $label,
                'data_mm' => $dataMm,
                'manual_overrides_mm' => [],
                'landmarks_normalized' => $landmarks,
                'photo_url' => $photoUrl,
                'photo_public_id' => $photoPublicId,
                'photo_disk' => $resolvedDisk,
                'source' => $source,
                'is_default' => $isFirst,
                'confirmed_at' => Carbon::now(),
            ]);

            if ($isAi) {
                $measurement->ai_baseline_mm = $dataMm;
                $measurement->save();
            }

            $this->recordSnapshot(
                $measurement,
                $isAi ? 'ai_extraction' : 'manual_entry',
            );

            return $measurement;
        });
    }

    /**
     * Create a measurement parked against a walk-in client's phone, before
     * they have a user account. AuthService::claimMeasurementsByPhone() at
     * signup rebinds these rows to the new user_id and clears the phone.
     *
     * Mirrors create() but with no user-scoped profile-limit (capped per
     * phone instead), is_default=false (a pending row isn't "owned" yet),
     * and no User::measurements() count check. AI baseline + snapshot
     * recording are preserved identically.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, array<string, float>>|null  $landmarks
     */
    public function createForPendingClient(
        string $pendingClientPhone,
        string $label,
        string $unit,
        array $data,
        string $source = 'manual',
        ?array $landmarks = null,
        ?string $photoUrl = null,
        ?string $photoPublicId = null,
        ?string $photoDisk = null,
    ): Measurement {
        $maxProfiles = config('blueprint.validation.max_measurement_profiles');
        $existing = Measurement::query()
            ->whereNull('user_id')
            ->where('pending_client_phone', $pendingClientPhone)
            ->count();
        if ($existing >= $maxProfiles) {
            throw ValidationException::withMessages([
                'measurements' => ["You can park a maximum of {$maxProfiles} measurement profiles per walk-in client."],
            ]);
        }

        $this->validateData($data);
        $this->validateUnit($unit);
        $this->validateLandmarks($landmarks);

        $dataMm = $this->converter->payloadToMm($data, $unit);
        $isAi = $source === 'ai_photo';
        $resolvedDisk = $photoDisk ?? ($photoPublicId ? 'local' : null);

        $measurement = DB::transaction(function () use (
            $pendingClientPhone,
            $label,
            $dataMm,
            $source,
            $isAi,
            $landmarks,
            $photoUrl,
            $photoPublicId,
            $resolvedDisk,
        ): Measurement {
            $measurement = Measurement::create([
                'user_id' => null,
                'pending_client_phone' => $pendingClientPhone,
                'label' => $label,
                'data_mm' => $dataMm,
                'manual_overrides_mm' => [],
                'landmarks_normalized' => $landmarks,
                'photo_url' => $photoUrl,
                'photo_public_id' => $photoPublicId,
                'photo_disk' => $resolvedDisk,
                'source' => $source,
                // Pending rows aren't default - that flag belongs to the user
                // after claim. claimByPhone() sets the first claimed row as
                // default if the user has no other measurements.
                'is_default' => false,
                'confirmed_at' => Carbon::now(),
            ]);

            if ($isAi) {
                $measurement->ai_baseline_mm = $dataMm;
                $measurement->save();
            }

            $this->recordSnapshot(
                $measurement,
                $isAi ? 'ai_extraction' : 'manual_entry',
            );

            return $measurement;
        });

        // Fire AFTER the transaction commits so the listener doesn't
        // observe a half-built row (and its SMS doesn't go out if the
        // create rolls back). Auto-invite SMS dedupe happens in the
        // listener; gating + tests live in config(measurements.auto_invite_*).
        PendingMeasurementCreated::dispatch($measurement);

        return $measurement;
    }

    /**
     * Claim every measurement parked against a phone number when the user
     * signs up with that phone. Returns the count of claimed rows.
     *
     * Called from AuthService::findOrCreateByPhone() (always) and
     * findOrCreateBySocialProvider() (when the social user already has a
     * phone - typically because they previously signed up via OTP).
     */
    public function claimByPhone(User $user): int
    {
        $phone = $user->phone;
        // Parked measurements go only to a verified owner of the phone.
        if ($phone === null || $phone === '' || $user->phone_verified_at === null) {
            return 0;
        }

        $count = DB::transaction(function () use ($user, $phone): int {
            $orphans = Measurement::query()
                ->whereNull('user_id')
                ->where('pending_client_phone', $phone)
                ->get();

            if ($orphans->isEmpty()) {
                return 0;
            }

            $userAlreadyHasMeasurement = $user->measurements()->exists();

            foreach ($orphans as $index => $orphan) {
                $shouldBeDefault = ! $userAlreadyHasMeasurement && $index === 0;
                $orphan->update([
                    'user_id' => $user->id,
                    'pending_client_phone' => null,
                    'is_default' => $shouldBeDefault,
                ]);
            }

            return $orphans->count();
        });

        if ($count > 0) {
            Log::info('Claimed pending measurements at signup', [
                'user_id' => $user->id,
                'phone' => $phone,
                'count' => $count,
            ]);
        }

        return $count;
    }

    /**
     * Admin force-claim: reassign a pending (orphan) measurement to a
     * specific user. Used by Filament when support fixes a typo'd phone
     * - e.g. a designer typed +233241234**5**67 but the actual client
     * phone is +233241234**6**67. Refuses to operate on a row that
     * already has a user_id (use the normal update path for that).
     *
     * Sets is_default=true if the target user has no other measurement,
     * matching the auto-claim behaviour at signup. Audit log is emitted
     * by the caller (Filament page) via LogsAdminActions.
     */
    public function claimByUserId(User $user, Measurement $measurement): Measurement
    {
        if ($measurement->user_id !== null) {
            throw ValidationException::withMessages([
                'measurement' => ['This measurement already belongs to a user. Use the standard edit flow.'],
            ]);
        }

        return DB::transaction(function () use ($user, $measurement): Measurement {
            $shouldBeDefault = ! $user->measurements()->exists();

            $measurement->update([
                'user_id' => $user->id,
                'pending_client_phone' => null,
                'is_default' => $shouldBeDefault,
            ]);

            Log::info('Force-claimed measurement to user via admin panel', [
                'user_id' => $user->id,
                'measurement_id' => $measurement->id,
            ]);

            return $measurement->refresh();
        });
    }

    /**
     * Update an existing measurement profile.
     *
     * Partial-update semantics: only the keys actually present in the input
     * are written. We use `array_key_exists` (not `isset` + `array_filter`)
     * so explicit nulls aren't silently dropped - that distinction matters
     * for any future nullable column. (BE-NIDLO-MEAS-04 / BE-H9)
     *
     * @param  array<string, mixed>  $attributes
     */
    public function update(Measurement $measurement, array $attributes): Measurement
    {
        // S1c - `unit` and `data` are still mutation-INPUTS (signalling
        // the user's input unit + values), but no longer columns. They
        // get converted to mm here and the only column we touch is
        // `data_mm` (plus label).
        $changes = [];

        if (array_key_exists('label', $attributes)) {
            if ($attributes['label'] === null) {
                throw ValidationException::withMessages([
                    'label' => ['The label field cannot be set to null.'],
                ]);
            }
            $changes['label'] = $attributes['label'];
        }

        $hasData = array_key_exists('data', $attributes);
        $hasUnit = array_key_exists('unit', $attributes);

        if ($hasData && $attributes['data'] === null) {
            throw ValidationException::withMessages([
                'data' => ['The data field cannot be set to null.'],
            ]);
        }
        if ($hasData) {
            $this->validateData($attributes['data']);
        }
        if ($hasUnit) {
            $this->validateUnit($attributes['unit']);
        }

        // Sprint 36 - accept landmark edits on update. The user can drag
        // dots on the LandmarkOverlay in the edit view; the new positions
        // replace `landmarks_normalized` so the next revisit renders the
        // overlay at the corrected coordinates. A null landmarks payload
        // here means "no change", NOT "clear the column" - passing null
        // would orphan the photo overlay on existing rows.
        if (array_key_exists('landmarks', $attributes)
            && is_array($attributes['landmarks'])
        ) {
            $this->validateLandmarks($attributes['landmarks']);
            $changes['landmarks_normalized'] = $attributes['landmarks'];
        }

        // Only re-derive data_mm when actual values arrive. A unit-only
        // patch with no new data is a no-op since storage is already mm
        // and no values changed.
        $dataChanged = false;
        if ($hasData) {
            $unit = $hasUnit ? $attributes['unit'] : 'cm';
            $newDataMm = $this->converter->payloadToMm($attributes['data'], $unit);
            $changes['data_mm'] = $newDataMm;
            $changes['confirmed_at'] = Carbon::now();
            $dataChanged = true;

            if (is_array($measurement->ai_baseline_mm)) {
                $changes['manual_overrides_mm'] = $this->computeOverrides(
                    $measurement->ai_baseline_mm,
                    $newDataMm,
                );
            }
        }

        if ($changes === []) {
            return $measurement;
        }

        return DB::transaction(function () use ($measurement, $changes, $dataChanged): Measurement {
            $measurement->update($changes);
            $measurement->refresh();

            // Snapshot only when the body values actually moved - label-only
            // edits aren't a measurement-state change.
            if ($dataChanged) {
                $this->recordSnapshot(
                    $measurement,
                    is_array($measurement->ai_baseline_mm)
                        ? 'manual_override'
                        : 'manual_entry',
                );
            }

            return $measurement;
        });
    }

    /**
     * Discard a single manual override on an AI-extracted measurement and
     * snap that one field back to the AI baseline value. The rest of the
     * profile is untouched. Used by S2's "reset to AI" UI.
     *
     * @throws ValidationException When the row has no AI baseline (manual
     *                             rows can't reset because there's nothing
     *                             to reset to).
     */
    public function resetFieldToBaseline(
        Measurement $measurement,
        string $section,
        string $field,
    ): Measurement {
        $baseline = $measurement->ai_baseline_mm;
        if (! is_array($baseline)) {
            throw ValidationException::withMessages([
                'measurement' => ['This measurement has no AI baseline to reset to.'],
            ]);
        }

        return DB::transaction(function () use ($measurement, $section, $field, $baseline): Measurement {
            $baselineValue = $baseline[$section][$field] ?? null;

            // Update data_mm[section][field] back to the baseline value
            $dataMm = $measurement->data_mm ?? [];
            if (! isset($dataMm[$section]) || ! is_array($dataMm[$section])) {
                $dataMm[$section] = [];
            }
            $dataMm[$section][$field] = $baselineValue;
            $measurement->data_mm = $dataMm;

            // Drop the entry from manual_overrides_mm; if the section is
            // now empty, drop the section too so the sparse map stays tidy.
            $overrides = $measurement->manual_overrides_mm ?? [];
            if (isset($overrides[$section][$field])) {
                unset($overrides[$section][$field]);
                if ($overrides[$section] === []) {
                    unset($overrides[$section]);
                }
            }
            $measurement->manual_overrides_mm = $overrides;

            $measurement->confirmed_at = Carbon::now();
            $measurement->save();
            $measurement->refresh();

            $this->recordSnapshot($measurement, 'reset_to_baseline');

            return $measurement;
        });
    }

    /**
     * Append a history row capturing the measurement's current state.
     * Called from create / update (when data changed) / reset / applyRescan
     * - wherever `data_mm` meaningfully moves. Pre-S4 measurements get a
     * single backfilled snapshot from the migration, so every row has at
     * least one history entry from day one.
     */
    public function recordSnapshot(
        Measurement $measurement,
        string $sourceKind,
        ?string $notes = null,
    ): MeasurementSnapshot {
        return MeasurementSnapshot::create([
            'measurement_id' => $measurement->id,
            'data_mm' => $measurement->data_mm ?? [],
            'source_kind' => $sourceKind,
            'notes' => $notes,
            'recorded_at' => Carbon::now(),
        ]);
    }

    /**
     * Compare an existing baseline (typically the latest confirmed
     * `data_mm`) against a freshly proposed payload (typically a new AI
     * scan), classifying every per-field delta into one of three tiers:
     *
     *   - auto:   |Δ| < RESCAN_AUTO_THRESHOLD_MM - silently accept
     *   - prompt: auto ≤ |Δ| < RESCAN_REJECT_THRESHOLD_MM - ask the user
     *   - reject: |Δ| ≥ reject - almost certainly an AI failure; refuse
     *
     * Fields that didn't change are omitted from the result. Fields that
     * are null in baseline but have a value in proposed (or vice versa)
     * are treated as a "prompt" tier with `delta_mm = null` so the UI
     * surfaces them for explicit confirmation.
     *
     * @param  array<string, array<string, int|null>>  $baseline
     * @param  array<string, array<string, int|null>>  $proposed
     * @return list<array{section: string, field: string, baselineMm: int|null, proposedMm: int|null, deltaMm: int|null, tier: string}>
     */
    public function compareDataMm(array $baseline, array $proposed): array
    {
        $deltas = [];
        $sections = array_unique([
            ...array_keys($baseline),
            ...array_keys($proposed),
        ]);

        foreach ($sections as $section) {
            $baseSection = $baseline[$section] ?? [];
            $propSection = $proposed[$section] ?? [];
            $fields = array_unique([
                ...array_keys($baseSection),
                ...array_keys($propSection),
            ]);

            foreach ($fields as $field) {
                $base = $baseSection[$field] ?? null;
                $prop = $propSection[$field] ?? null;

                if ($base === $prop) {
                    continue;
                }

                if ($base === null || $prop === null) {
                    $deltas[] = [
                        'section' => $section,
                        'field' => $field,
                        'baselineMm' => $base,
                        'proposedMm' => $prop,
                        'deltaMm' => null,
                        'tier' => self::TIER_PROMPT,
                    ];

                    continue;
                }

                $delta = $prop - $base;
                $abs = abs($delta);
                $tier = match (true) {
                    $abs < self::RESCAN_AUTO_THRESHOLD_MM => self::TIER_AUTO,
                    $abs < self::RESCAN_REJECT_THRESHOLD_MM => self::TIER_PROMPT,
                    default => self::TIER_REJECT,
                };

                $deltas[] = [
                    'section' => $section,
                    'field' => $field,
                    'baselineMm' => $base,
                    'proposedMm' => $prop,
                    'deltaMm' => $delta,
                    'tier' => $tier,
                ];
            }
        }

        return $deltas;
    }

    /**
     * Apply a re-scan to an existing measurement profile. The proposed
     * payload is converted to mm, diffed against the current state, and
     * applied in tiers:
     *
     *   - auto   → applied silently
     *   - prompt → applied only if the section/field is in `confirmedFields`
     *   - reject → never applied (the response surfaces them so the UI can
     *              show "this looks unrealistic, please re-scan")
     *
     * Returns a structured result the resolver hands back to the client
     * so the UI can render the per-field tier breakdown.
     *
     * @param  array<string, mixed>  $proposedData  Raw input (cm/inches per `unit`)
     * @param  list<array{section: string, field: string}>  $confirmedFields
     * @return array{measurement: Measurement, deltas: list<array<string, mixed>>, applied: list<array{section: string, field: string}>, rejected: list<array{section: string, field: string}>}
     */
    public function applyRescan(
        Measurement $measurement,
        array $proposedData,
        string $unit,
        array $confirmedFields = [],
    ): array {
        $this->validateData($proposedData);
        $this->validateUnit($unit);

        $proposedMm = $this->converter->payloadToMm($proposedData, $unit);
        $baselineMm = $measurement->data_mm ?? [];
        $deltas = $this->compareDataMm($baselineMm, $proposedMm);

        // Index confirmedFields for O(1) lookup.
        $confirmKeys = [];
        foreach ($confirmedFields as $cf) {
            if (isset($cf['section'], $cf['field'])) {
                $confirmKeys["{$cf['section']}.{$cf['field']}"] = true;
            }
        }

        $applied = [];
        $rejected = [];
        $newDataMm = $baselineMm;

        foreach ($deltas as $d) {
            $key = "{$d['section']}.{$d['field']}";

            if ($d['tier'] === self::TIER_REJECT) {
                $rejected[] = ['section' => $d['section'], 'field' => $d['field']];

                continue;
            }

            $shouldApply = $d['tier'] === self::TIER_AUTO
                || isset($confirmKeys[$key]);

            if (! $shouldApply) {
                continue;
            }

            if (! isset($newDataMm[$d['section']]) || ! is_array($newDataMm[$d['section']])) {
                $newDataMm[$d['section']] = [];
            }
            $newDataMm[$d['section']][$d['field']] = $d['proposedMm'];
            $applied[] = ['section' => $d['section'], 'field' => $d['field']];
        }

        // No changes? Skip the write entirely - the rescan was either all
        // unchanged or all rejected/un-confirmed.
        if ($applied === []) {
            return [
                'measurement' => $measurement,
                'deltas' => $deltas,
                'applied' => [],
                'rejected' => $rejected,
            ];
        }

        $updated = DB::transaction(function () use ($measurement, $newDataMm): Measurement {
            $measurement->data_mm = $newDataMm;

            // Recompute manual_overrides_mm relative to the AI baseline,
            // if any. Re-scan changes are NOT human overrides (they came
            // from the camera), but they DO move data_mm away from the
            // original AI baseline, so the diff naturally widens.
            if (is_array($measurement->ai_baseline_mm)) {
                $measurement->manual_overrides_mm = $this->computeOverrides(
                    $measurement->ai_baseline_mm,
                    $newDataMm,
                );
            }

            $measurement->confirmed_at = Carbon::now();
            $measurement->save();
            $measurement->refresh();

            $this->recordSnapshot($measurement, 'rescan_applied');

            return $measurement;
        });

        return [
            'measurement' => $updated,
            'deltas' => $deltas,
            'applied' => $applied,
            'rejected' => $rejected,
        ];
    }

    /**
     * Compute the sparse field-level diff between an AI baseline and the
     * current `data_mm`. Only fields whose values differ end up in the
     * result - empty sections are dropped. Both arguments are mm-integer
     * payloads of the shape `{section: {field: int|null}}`.
     *
     * @param  array<string, array<string, int|null>>  $baseline
     * @param  array<string, array<string, int|null>>  $current
     * @return array<string, array<string, int|null>>
     */
    public function computeOverrides(array $baseline, array $current): array
    {
        $overrides = [];
        $sections = array_unique([...array_keys($baseline), ...array_keys($current)]);

        foreach ($sections as $section) {
            $baseSection = $baseline[$section] ?? [];
            $currSection = $current[$section] ?? [];
            $sectionOverrides = [];
            $fields = array_unique([...array_keys($baseSection), ...array_keys($currSection)]);

            foreach ($fields as $field) {
                $baseValue = $baseSection[$field] ?? null;
                $currValue = $currSection[$field] ?? null;
                if ($baseValue !== $currValue) {
                    $sectionOverrides[$field] = $currValue;
                }
            }

            if ($sectionOverrides !== []) {
                $overrides[$section] = $sectionOverrides;
            }
        }

        return $overrides;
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
     * before soft-deleting - an admin reading the row directly sees no
     * PII. (BE-NIDLO-MEAS-07)
     */
    public function delete(Measurement $measurement): bool
    {
        // Wrap PII-wipe → soft-delete → reassign-default in a transaction
        // so a mid-flight failure can't leave the row in a half-purged
        // state (data wiped but row still active, or default-flag stranded
        // on the dying row). (B-LV-02)
        // Capture the photo reference BEFORE the transaction wipes the
        // row - the cleanup call lives outside the DB transaction so a
        // network blip on the storage backend doesn't roll back the
        // deletion. We accept the small risk of an orphaned asset over
        // the larger risk of leaving the user with un-deletable PII.
        $photoPublicId = $measurement->photo_public_id;
        $photoDisk = $measurement->photo_disk;

        $deleted = DB::transaction(function () use ($measurement): bool {
            $wasDefault = $measurement->is_default;
            $userId = $measurement->user_id;

            // Wipe every column that holds body-measurement PII. S2.5c
            // also clears the photo references (the asset itself is
            // removed from its disk AFTER the transaction below).
            // ai_baseline_mm bypasses fillable so set it via property
            // accessor. (B-LV-05)
            $measurement->update([
                'data_mm' => [],
                'manual_overrides_mm' => [],
                'landmarks_normalized' => null,
                'photo_url' => null,
                'photo_public_id' => null,
                'photo_disk' => null,
                'label' => '[deleted]',
            ]);
            $measurement->ai_baseline_mm = null;
            $measurement->save();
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

        // Best-effort disk cleanup. The storage service swallows its own
        // errors and logs - the row is already wiped + soft-deleted, so
        // any leftover asset is an orphan we sweep with retention tasks.
        $this->photoStorage->delete($photoPublicId, $photoDisk);

        return $deleted;
    }

    /**
     * Set a measurement as the default for its user, unsetting any other.
     */
    public function setDefault(Measurement $measurement): Measurement
    {
        // Wrap unset-all + set-one in a transaction. If the second update
        // fails after the first succeeds, the user would lose ALL defaults
        // - silently. (B-LV-02)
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
     * Reject unit strings the converter doesn't support, BEFORE the
     * converter's InvalidArgumentException leaks to the GraphQL layer
     * as a generic 500. (S-13)
     *
     * @throws ValidationException
     */
    private function validateUnit(string $unit): void
    {
        if (! in_array($unit, ['cm', 'inches'], true)) {
            throw ValidationException::withMessages([
                'unit' => ["Unit must be 'cm' or 'inches'."],
            ]);
        }
    }

    /**
     * Validate the measurement data structure against config-defined fields.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    /**
     * Landmarks are the pose points drawn over the scan photo: a small map
     * of `{name: {x, y, visibility?, z?}}` with normalised coordinates. The
     * client sends them back after the user drags the dots, so anything
     * else (oversized payloads, nested junk, strings) is refused.
     *
     * @param  array<mixed>|null  $landmarks
     */
    private function validateLandmarks(?array $landmarks): void
    {
        if ($landmarks === null) {
            return;
        }

        $invalid = ValidationException::withMessages([
            'landmarks' => ['The landmark points are not valid. Please redo the scan.'],
        ]);

        if (count($landmarks) > 64) {
            throw $invalid;
        }

        foreach ($landmarks as $name => $point) {
            if (! is_string($name) || preg_match('/^[a-z0-9_]{1,40}$/i', $name) !== 1 || ! is_array($point)) {
                throw $invalid;
            }
            if (array_diff(array_keys($point), ['x', 'y', 'z', 'visibility']) !== []
                || ! isset($point['x'], $point['y'])) {
                throw $invalid;
            }
            foreach ($point as $value) {
                // MediaPipe can place a point slightly off-frame, so allow a margin.
                if (! is_int($value) && ! is_float($value)) {
                    throw $invalid;
                }
                if ($value < -1.0 || $value > 2.0) {
                    throw $invalid;
                }
            }
        }
    }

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
