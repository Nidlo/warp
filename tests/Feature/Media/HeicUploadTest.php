<?php

declare(strict_types=1);

use App\Services\Media\ImageMetadataStripper;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

function heicSupported(): bool
{
    return class_exists(Imagick::class) && in_array('HEIC', Imagick::queryFormats(), true);
}

it('converts an iPhone HEIC photo to a metadata-free JPEG', function () {
    $upload = new UploadedFile(base_path('tests/Fixtures/media/red.heic'), 'IMG_0001.heic', 'image/heic', null, true);

    ['bytes' => $bytes, 'extension' => $extension] = ImageMetadataStripper::clean($upload);

    $info = getimagesizefromstring($bytes);
    expect($extension)->toBe('jpg')
        ->and($info['mime'])->toBe('image/jpeg')
        ->and($info[0])->toBe(16)
        ->and(@exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes)) ?: [])->not->toHaveKey('GPSLatitude');
})->skip(fn () => ! heicSupported(), 'Imagick on this machine cannot read HEIC.');

it('asks for a JPEG when a HEIC photo cannot be read', function () {
    $upload = UploadedFile::fake()->create('broken.heic', 1, 'image/heic');

    expect(fn () => ImageMetadataStripper::clean($upload))
        ->toThrow(ValidationException::class, 'Please upload it as a JPEG or PNG instead.');
});

it('leaves a PDF document untouched', function () {
    $pdf = UploadedFile::fake()->createWithContent('id.pdf', "%PDF-1.4\n%test\n");

    expect(ImageMetadataStripper::clean($pdf)['bytes'])->toBe("%PDF-1.4\n%test\n");
});
