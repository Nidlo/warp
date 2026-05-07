<?php

declare(strict_types=1);

use App\Models\Measurement;
use App\Models\User;
use App\Services\Measurement\MeasurementPhotoStorage;
use App\Services\Media\ImageKitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    // Local disk default — no third-party calls during these tests.
    Config::set('measurements.photo_disk', 'local');
    Config::set('measurements.local_disk', 'local');
    Config::set('measurements.photo_signed_url_ttl_minutes', 30);
    Storage::fake('local');

    $this->storage = new MeasurementPhotoStorage(new ImageKitService(null));
});

it('stores a photo on the local disk by default', function () {
    $file = UploadedFile::fake()->image('scan.jpg');

    $result = $this->storage->store($file);

    expect($result)->not->toBeNull();
    expect($result['disk'])->toBe('local');
    expect($result['url'])->toBeNull();
    expect($result['public_id'])->toStartWith('measurements/');
    expect($result['public_id'])->toEndWith('.jpg');

    Storage::disk('local')->assertExists($result['public_id']);
});

it('builds a signed Laravel route as the URL on local disk', function () {
    $user = User::factory()->client()->create();
    $measurement = Measurement::factory()->for($user)->create([
        'photo_public_id' => 'measurements/abc.jpg',
        'photo_disk' => 'local',
        'photo_url' => null,
    ]);

    $url = $this->storage->urlFor($measurement);

    expect($url)->not->toBeNull();
    expect($url)->toContain("/api/measurements/{$measurement->id}/photo");
    expect($url)->toContain('signature=');
});

it('returns null URL when the row has no photo', function () {
    $user = User::factory()->client()->create();
    $measurement = Measurement::factory()->for($user)->create([
        'photo_public_id' => null,
        'photo_url' => null,
        'photo_disk' => null,
    ]);

    expect($this->storage->urlFor($measurement))->toBeNull();
});

it('removes the file from the local disk on delete', function () {
    $file = UploadedFile::fake()->image('scan.jpg');
    $stored = $this->storage->store($file);

    Storage::disk('local')->assertExists($stored['public_id']);

    $this->storage->delete($stored['public_id'], 'local');

    Storage::disk('local')->assertMissing($stored['public_id']);
});

it('swallows storage errors on delete (no-throw contract)', function () {
    // Asset already gone, or disk briefly unreachable. The contract is
    // "log + carry on" — never let a delete failure block a soft-delete
    // upstream.
    expect(fn () => $this->storage->delete('measurements/does-not-exist.jpg', 'local'))
        ->not->toThrow(\Throwable::class);
});

it('falls back to local storage when disk config is unrecognised', function () {
    Config::set('measurements.photo_disk', 'mars');

    $file = UploadedFile::fake()->image('scan.jpg');
    $result = $this->storage->store($file);

    expect($result['disk'])->toBe('local');
});

it('returns the cached URL on imagekit disk without hitting the CDN', function () {
    $user = User::factory()->client()->create();
    $measurement = Measurement::factory()->for($user)->create([
        'photo_public_id' => 'fileId_x',
        'photo_url' => 'https://ik.imagekit.io/snad/x.jpg',
        'photo_disk' => 'imagekit',
    ]);

    expect($this->storage->urlFor($measurement))->toBe('https://ik.imagekit.io/snad/x.jpg');
});
