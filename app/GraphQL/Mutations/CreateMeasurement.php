<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\ScanJobStatus;
use App\Models\Measurement;
use App\Models\MeasurementScanJob;
use App\Models\User;
use App\Services\Auth\PhoneValidationService;
use App\Services\Measurement\MeasurementService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class CreateMeasurement
{
    public function __construct(
        private MeasurementService $measurementService,
    ) {}

    /**
     * @param  array{input: array{label: string, unit?: string, data: array, source?: string, landmarks?: array, scanJobId?: string, pendingClientPhone?: string}}  $args
     */
    public function __invoke(mixed $root, array $args): Measurement
    {
        $input = $args['input'];

        /** @var User $user */
        $user = Auth::user();

        $photo = $this->photoFromScan($user, $input['scanJobId'] ?? null);
        // Only a real scan makes a measurement AI-sourced (and gives it an
        // AI baseline); anything else is a manual entry.
        $source = $input['source'] ?? 'manual';
        if ($photo === null && $source === 'ai_photo') {
            $source = 'manual';
        }
        if ($photo !== null) {
            $source = 'ai_photo';
        }

        $rawPhone = isset($input['pendingClientPhone'])
            ? trim((string) $input['pendingClientPhone'])
            : '';

        if ($rawPhone !== '') {
            $this->assertDesigner($user);
            // Mirror CreateInternalOrder: accept loose user input (raw
            // digits, local-format leading zero, missing +), normalize,
            // then validate the canonical E.164 result.
            $pendingPhone = PhoneValidationService::normalize($rawPhone);
            $this->assertE164($pendingPhone);

            return $this->measurementService->createForPendingClient(
                pendingClientPhone: $pendingPhone,
                label: $input['label'],
                unit: $input['unit'] ?? 'cm',
                data: $input['data'],
                source: $source,
                landmarks: $input['landmarks'] ?? null,
                photoUrl: $photo['url'] ?? null,
                photoPublicId: $photo['public_id'] ?? null,
                photoDisk: $photo['disk'] ?? null,
            );
        }

        return $this->measurementService->create(
            user: $user,
            label: $input['label'],
            unit: $input['unit'] ?? 'cm',
            data: $input['data'],
            source: $source,
            landmarks: $input['landmarks'] ?? null,
            photoUrl: $photo['url'] ?? null,
            photoPublicId: $photo['public_id'] ?? null,
            photoDisk: $photo['disk'] ?? null,
        );
    }

    /**
     * Where the scan's photo is stored, taken from the caller's own completed
     * scan job. The client never supplies storage references: a forged
     * reference would let it read or delete any stored file.
     *
     * @return array{url: ?string, public_id: ?string, disk: ?string}|null
     */
    private function photoFromScan(User $user, ?string $scanJobId): ?array
    {
        if ($scanJobId === null || $scanJobId === '') {
            return null;
        }

        $job = MeasurementScanJob::query()
            ->whereKey($scanJobId)
            ->where('user_id', $user->id)
            ->where('status', ScanJobStatus::Completed)
            ->first();

        if ($job === null) {
            throw ValidationException::withMessages([
                'scanJobId' => ['We could not find that scan. Please run the scan again.'],
            ]);
        }

        $result = $job->result_data ?? [];
        $publicId = $result['photoPublicId'] ?? null;

        // One stored photo backs one measurement: deleting either copy would
        // otherwise remove the photo from both.
        if ($publicId !== null && Measurement::query()->where('photo_public_id', $publicId)->exists()) {
            throw ValidationException::withMessages([
                'scanJobId' => ['This scan has already been saved.'],
            ]);
        }

        return [
            'url' => $result['photoUrl'] ?? null,
            'public_id' => $publicId,
            'disk' => $result['photoDisk'] ?? null,
        ];
    }

    /**
     * Only designers can park a measurement against a walk-in's phone.
     * Clients submitting `pendingClientPhone` would let anyone seed
     * measurements for any phone number - a hostile-takeover footgun.
     */
    private function assertDesigner(User $user): void
    {
        if (! $user->isDesigner()) {
            throw ValidationException::withMessages([
                'pendingClientPhone' => ['Only designers can save measurements for a walk-in client.'],
            ]);
        }
    }

    /**
     * Cheap E.164 shape check (matches the orders.client_phone validation
     * already in CreateInternalOrder). Strict format validation lives in
     * the phone-utility used elsewhere; this guard exists to reject
     * obvious garbage at the boundary.
     */
    private function assertE164(string $phone): void
    {
        if (! preg_match('/^\+[1-9]\d{6,14}$/', $phone)) {
            throw ValidationException::withMessages([
                'pendingClientPhone' => ['Use international format, e.g. +233241234567.'],
            ]);
        }
    }
}
