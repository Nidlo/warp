<?php

declare(strict_types=1);

use App\Enums\DocumentType;
use App\Models\DesignerProfile;
use App\Models\User;
use App\Models\VerificationDocument;
use App\Services\Media\ImageKitService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;

uses(RefreshDatabase::class);

/**
 * Build a real PNG UploadedFile whose bytes are deterministic per
 * $seed. Two calls with the same seed produce byte-identical files,
 * so SHA-256 dedup matches; different seeds produce different
 * hashes. Laravel's UploadedFile::fake()->image() reseeds randomly
 * on every call, which would defeat the dedup check.
 */
function dedupImage(string $seed): UploadedFile
{
    $im = imagecreatetruecolor(20, 20);
    $color = crc32($seed);
    imagefilledrectangle($im, 0, 0, 19, 19, $color);
    $path = tempnam(sys_get_temp_dir(), 'dedup_').'.png';
    imagepng($im, $path);
    imagedestroy($im);

    return new UploadedFile(
        path: $path,
        originalName: 'pic.png',
        mimeType: 'image/png',
        test: true,
    );
}

it('reuses the avatar without re-uploading when the same file is sent twice', function () {
    $user = User::factory()->client()->create([
        'avatar_url' => null,
        'avatar_public_id' => null,
        'avatar_file_hash' => null,
    ]);

    $uploadCount = 0;
    $imageKit = Mockery::mock(ImageKitService::class);
    $imageKit->shouldReceive('upload')->andReturnUsing(function () use (&$uploadCount) {
        $uploadCount++;

        return [
            'url' => 'https://ik.test/avatars/abc.png',
            'thumbnail_url' => 'https://ik.test/avatars/abc.png?thumb',
            'public_id' => 'file-abc',
            'tags' => [],
        ];
    });
    $imageKit->shouldReceive('delete')->andReturn(true);
    app()->instance(ImageKitService::class, $imageKit);

    $resolver = app(\App\GraphQL\Mutations\UpdateAvatar::class);
    $this->actingAs($user, 'sanctum');

    // First upload: goes through normally.
    $resolver(null, ['file' => dedupImage('avatar-bytes')]);

    expect($uploadCount)->toBe(1);
    expect($user->fresh()->avatar_file_hash)->not->toBeNull();

    // Same bytes, re-uploaded. Dedup short-circuits before ImageKit.
    $resolver(null, ['file' => dedupImage('avatar-bytes')]);

    expect($uploadCount)->toBe(1);
});

it('still uploads when the user sends a different image as a new avatar', function () {
    $user = User::factory()->client()->create([
        'avatar_url' => 'https://ik.test/avatars/old.png',
        'avatar_public_id' => 'file-old',
        'avatar_file_hash' => hash('sha256', 'first-bytes'),
    ]);

    $uploadCount = 0;
    $imageKit = Mockery::mock(ImageKitService::class);
    $imageKit->shouldReceive('upload')->andReturnUsing(function () use (&$uploadCount) {
        $uploadCount++;

        return [
            'url' => 'https://ik.test/avatars/new.png',
            'thumbnail_url' => 'https://ik.test/avatars/new.png?thumb',
            'public_id' => 'file-new',
            'tags' => [],
        ];
    });
    $imageKit->shouldReceive('delete')->andReturn(true);
    app()->instance(ImageKitService::class, $imageKit);

    $resolver = app(\App\GraphQL\Mutations\UpdateAvatar::class);
    $this->actingAs($user, 'sanctum');
    $resolver(null, ['file' => dedupImage('different-bytes')]);

    expect($uploadCount)->toBe(1);
    expect($user->fresh()->avatar_public_id)->toBe('file-new');
});

it('reuses the portfolio entry when the same image is added twice', function () {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id, 'portfolio_images' => []]);

    $uploadCount = 0;
    $imageKit = Mockery::mock(ImageKitService::class);
    $imageKit->shouldReceive('upload')->andReturnUsing(function () use (&$uploadCount) {
        $uploadCount++;

        return [
            'url' => "https://ik.test/portfolio/{$uploadCount}.png",
            'thumbnail_url' => "https://ik.test/portfolio/{$uploadCount}.png?thumb",
            'public_id' => "file-{$uploadCount}",
            'tags' => [],
        ];
    });
    app()->instance(ImageKitService::class, $imageKit);

    $resolver = app(\App\GraphQL\Mutations\AddPortfolioImage::class);
    $this->actingAs($designer, 'sanctum');
    $resolver(null, ['file' => dedupImage('portfolio-bytes')]);
    $profile = $resolver(null, ['file' => dedupImage('portfolio-bytes')]);

    expect($uploadCount)->toBe(1);
    expect($profile->fresh()->portfolio_images)->toHaveCount(1);
});

it('reuses the verification document when the same file is sent twice for the same type', function () {
    $user = User::factory()->client()->create();

    $uploadCount = 0;
    $imageKit = Mockery::mock(ImageKitService::class);
    $imageKit->shouldReceive('upload')->andReturnUsing(function () use (&$uploadCount) {
        $uploadCount++;

        return [
            'url' => 'https://ik.test/verification/doc.png',
            'thumbnail_url' => 'https://ik.test/verification/doc.png?thumb',
            'public_id' => 'doc-1',
            'tags' => [],
        ];
    });
    app()->instance(ImageKitService::class, $imageKit);

    $resolver = app(\App\GraphQL\Mutations\UploadVerificationDocument::class);
    $this->actingAs($user, 'sanctum');
    $first = $resolver(null, [
        'file' => dedupImage('doc-bytes'),
        'type' => DocumentType::NationalId->value,
    ]);
    $second = $resolver(null, [
        'file' => dedupImage('doc-bytes'),
        'type' => DocumentType::NationalId->value,
    ]);

    expect($uploadCount)->toBe(1);
    expect($second->id)->toBe($first->id);
    expect(VerificationDocument::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('releases the previous pending verification doc when a different file is uploaded for the same type', function () {
    $user = User::factory()->client()->create();

    $uploadCount = 0;
    $deletedIds = [];
    $imageKit = Mockery::mock(ImageKitService::class);
    $imageKit->shouldReceive('upload')->andReturnUsing(function () use (&$uploadCount) {
        $uploadCount++;

        return [
            'url' => "https://ik.test/verification/doc-{$uploadCount}.png",
            'thumbnail_url' => "https://ik.test/verification/doc-{$uploadCount}.png?thumb",
            'public_id' => "doc-{$uploadCount}",
            'tags' => [],
        ];
    });
    $imageKit->shouldReceive('delete')->andReturnUsing(function (string $publicId) use (&$deletedIds) {
        $deletedIds[] = $publicId;

        return true;
    });
    app()->instance(ImageKitService::class, $imageKit);

    $resolver = app(\App\GraphQL\Mutations\UploadVerificationDocument::class);
    $this->actingAs($user, 'sanctum');

    // First upload - regular pending submission.
    $first = $resolver(null, [
        'file' => dedupImage('original-doc'),
        'type' => DocumentType::NationalId->value,
    ]);
    // User uploads a DIFFERENT file for the same type. The old pending
    // row + its ImageKit asset must be released so the reviewer sees
    // only the current submission.
    $second = $resolver(null, [
        'file' => dedupImage('replacement-doc'),
        'type' => DocumentType::NationalId->value,
    ]);

    expect($uploadCount)->toBe(2);
    expect($deletedIds)->toBe(['doc-1']);
    expect(VerificationDocument::query()->where('user_id', $user->id)->count())->toBe(1);
    expect($second->id)->not->toBe($first->id);
});

it('leaves approved verification docs untouched and creates a new pending row alongside', function () {
    $user = User::factory()->client()->create();
    $approved = VerificationDocument::create([
        'user_id' => $user->id,
        'type' => DocumentType::NationalId,
        'document_url' => 'https://ik.test/verification/approved.png',
        'document_public_id' => 'approved-doc',
        'document_file_hash' => hash('sha256', 'historical-bytes'),
        'status' => \App\Enums\DocumentStatus::Approved,
    ]);

    $imageKit = Mockery::mock(ImageKitService::class);
    $imageKit->shouldReceive('upload')->andReturn([
        'url' => 'https://ik.test/verification/new.png',
        'thumbnail_url' => 'https://ik.test/verification/new.png?thumb',
        'public_id' => 'new-doc',
        'tags' => [],
    ]);
    $imageKit->shouldNotReceive('delete');
    app()->instance(ImageKitService::class, $imageKit);

    $resolver = app(\App\GraphQL\Mutations\UploadVerificationDocument::class);
    $this->actingAs($user, 'sanctum');
    $resolver(null, [
        'file' => dedupImage('fresh-attempt'),
        'type' => DocumentType::NationalId->value,
    ]);

    expect(VerificationDocument::query()->where('user_id', $user->id)->count())->toBe(2);
    expect($approved->fresh())->not->toBeNull();
});
