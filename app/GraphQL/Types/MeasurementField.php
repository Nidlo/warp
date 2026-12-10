<?php

declare(strict_types=1);

namespace App\GraphQL\Types;

use App\Models\Measurement;
use App\Services\Measurement\MeasurementPhotoStorage;

/**
 * Computed fields on `MeasurementType`.
 *
 * `photoUrl` is intentionally NOT a column read - the URL shape depends
 * on which storage disk holds the photo (local signed route /
 * ImageKit CDN URL / S3 temporary URL). Building it at read time means
 * we can flip the disk via env without rewriting any persisted data.
 */
final readonly class MeasurementField
{
    public function __construct(
        private MeasurementPhotoStorage $photoStorage,
    ) {}

    public function photoUrl(Measurement $measurement): ?string
    {
        return $this->photoStorage->urlFor($measurement);
    }
}
