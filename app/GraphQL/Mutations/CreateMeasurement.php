<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\Measurement;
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
     * @param  array{input: array{label: string, unit?: string, data: array, source?: string, landmarks?: array, photoUrl?: string, photoPublicId?: string, photoDisk?: string, pendingClientPhone?: string}}  $args
     */
    public function __invoke(mixed $root, array $args): Measurement
    {
        $input = $args['input'];

        /** @var User $user */
        $user = Auth::user();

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
                source: $input['source'] ?? 'manual',
                landmarks: $input['landmarks'] ?? null,
                photoUrl: $input['photoUrl'] ?? null,
                photoPublicId: $input['photoPublicId'] ?? null,
                photoDisk: $input['photoDisk'] ?? null,
            );
        }

        return $this->measurementService->create(
            user: $user,
            label: $input['label'],
            unit: $input['unit'] ?? 'cm',
            data: $input['data'],
            source: $input['source'] ?? 'manual',
            landmarks: $input['landmarks'] ?? null,
            photoUrl: $input['photoUrl'] ?? null,
            photoPublicId: $input['photoPublicId'] ?? null,
            photoDisk: $input['photoDisk'] ?? null,
        );
    }

    /**
     * Only designers can park a measurement against a walk-in's phone.
     * Clients submitting `pendingClientPhone` would let anyone seed
     * measurements for any phone number — a hostile-takeover footgun.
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
