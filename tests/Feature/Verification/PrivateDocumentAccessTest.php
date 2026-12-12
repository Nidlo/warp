<?php

declare(strict_types=1);

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Measurement;
use App\Models\MeasurementScanJob;
use App\Models\User;
use App\Models\VerificationDocument;
use Database\Seeders\AdminRoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/**
 * Identity documents and unsaved scan photos are private: a short-lived
 * signed link, and only the owner or a verification reviewer may open one.
 */
beforeEach(function (): void {
    Storage::fake('local');
    $this->seed(AdminRoleSeeder::class);
    $this->owner = User::factory()->client()->create();
    Storage::disk('local')->put("verification/{$this->owner->id}/id.png", 'id-bytes');
    $this->document = VerificationDocument::create([
        'user_id' => $this->owner->id,
        'type' => DocumentType::NationalId,
        'document_url' => null,
        'document_public_id' => "verification/{$this->owner->id}/id.png",
        'document_file_hash' => 'hash',
        'status' => DocumentStatus::Pending,
    ]);
});

it('lets the owner open their own document through the signed link', function (): void {
    $this->actingAs($this->owner)->get($this->document->fileUrl())->assertOk();
});

it('lets a verification reviewer open it', function (): void {
    $reviewer = User::factory()->create();
    $reviewer->assignRole('support');

    $this->actingAs($reviewer, 'admin')->get($this->document->adminFileUrl())->assertOk();
});

it('refuses anyone else', function (): void {
    $stranger = User::factory()->client()->create();

    $this->actingAs($stranger)->get($this->document->fileUrl())->assertNotFound();
});

it('refuses an unsigned link', function (): void {
    $this->actingAs($this->owner)
        ->get("/verification-documents/{$this->document->id}/file")
        ->assertForbidden();
});

it('deletes the photo of a scan that expired without being saved', function (): void {
    $user = User::factory()->client()->create();
    Storage::disk('local')->put('measurements/unsaved.jpg', 'body');
    Storage::disk('local')->put('measurements/saved.jpg', 'body');
    MeasurementScanJob::factory()
        ->completed(['photoPublicId' => 'measurements/unsaved.jpg', 'photoDisk' => 'local'])
        ->create(['user_id' => $user->id, 'expires_at' => now()->subMinute()]);
    MeasurementScanJob::factory()
        ->completed(['photoPublicId' => 'measurements/saved.jpg', 'photoDisk' => 'local'])
        ->create(['user_id' => $user->id, 'expires_at' => now()->subMinute()]);
    Measurement::factory()->create([
        'user_id' => $user->id,
        'photo_public_id' => 'measurements/saved.jpg',
        'photo_disk' => 'local',
    ]);

    $this->artisan('scan-jobs:purge-expired')->assertSuccessful();

    expect(Storage::disk('local')->exists('measurements/unsaved.jpg'))->toBeFalse()
        ->and(Storage::disk('local')->exists('measurements/saved.jpg'))->toBeTrue();
});

it('opens the admin link only in an admin session', function () {
    $reviewer = User::factory()->create();
    $reviewer->assignRole('support');

    $this->actingAs($reviewer, 'web')
        ->get($this->document->adminFileUrl())
        ->assertRedirect('/admin/login');
});

it('opens the owner link in the app session', function () {
    $this->actingAs($this->owner, 'web')->get($this->document->fileUrl())->assertOk();
});
