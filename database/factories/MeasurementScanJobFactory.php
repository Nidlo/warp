<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ScanJobErrorCategory;
use App\Enums\ScanJobStatus;
use App\Models\MeasurementScanJob;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MeasurementScanJob>
 */
class MeasurementScanJobFactory extends Factory
{
    protected $model = MeasurementScanJob::class;

    /**
     * Default state: queued, with a fake front-image path. Tests that need
     * actual file contents should write via Storage::disk('local')->put(...)
     * themselves - the factory doesn't fake the disk to keep test boundaries
     * explicit.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $id = $this->faker->uuid();

        return [
            'id' => $id,
            'user_id' => User::factory(),
            'status' => ScanJobStatus::Queued,
            'front_image_path' => "scan-jobs/{$id}/front.jpg",
            'side_image_path' => null,
            'height_cm' => 170,
            'reference_object_cm' => null,
            'result_data' => null,
            'error_category' => null,
            'error_message' => null,
            'started_at' => null,
            'completed_at' => null,
            'expires_at' => now()->addHours(MeasurementScanJob::RETENTION_HOURS),
        ];
    }

    public function running(): self
    {
        return $this->state(fn () => [
            'status' => ScanJobStatus::Running,
            'started_at' => now()->subSeconds(15),
        ]);
    }

    /**
     * @param  array<string, mixed>  $resultData
     */
    public function completed(array $resultData = []): self
    {
        return $this->state(fn () => [
            'status' => ScanJobStatus::Completed,
            'started_at' => now()->subSeconds(45),
            'completed_at' => now(),
            'result_data' => $resultData,
            'expires_at' => now()->addMinutes(5),
        ]);
    }

    public function failed(
        ScanJobErrorCategory $category = ScanJobErrorCategory::UpstreamError,
        string $message = 'Upstream returned 500.',
    ): self {
        $status = $category === ScanJobErrorCategory::ImageQuality
            ? ScanJobStatus::ImageRejected
            : ScanJobStatus::Failed;

        return $this->state(fn () => [
            'status' => $status,
            'started_at' => now()->subSeconds(20),
            'completed_at' => now(),
            'error_category' => $category,
            'error_message' => $message,
        ]);
    }
}
