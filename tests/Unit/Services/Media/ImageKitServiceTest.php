<?php

declare(strict_types=1);

use App\Services\Media\ImageKitService;
use Illuminate\Http\UploadedFile;
use ImageKit\ImageKit;

uses(Tests\TestCase::class);

it('uploads to the env-scoped folder prefix from config', function () {
    config()->set('imagekit.folder_prefix', 'nidlo/testing');

    $captured = [];
    $sdk = Mockery::mock(ImageKit::class);
    $sdk->shouldReceive('uploadFile')
        ->once()
        ->andReturnUsing(function (array $params) use (&$captured) {
            $captured = $params;

            return (object) ['result' => (object) [
                'url' => 'https://ik.imagekit.io/snad/nidlo/testing/avatars/foo.jpg',
                'fileId' => 'file_abc',
            ]];
        });

    $service = new ImageKitService($sdk);
    $service->upload(UploadedFile::fake()->image('avatar.jpg'), 'avatars');

    expect($captured['folder'])->toBe('/nidlo/testing/avatars');
});

it('honours an overridden IMAGEKIT_FOLDER_PREFIX from config', function () {
    config()->set('imagekit.folder_prefix', 'custom/path');

    $captured = [];
    $sdk = Mockery::mock(ImageKit::class);
    $sdk->shouldReceive('uploadFile')
        ->once()
        ->andReturnUsing(function (array $params) use (&$captured) {
            $captured = $params;

            return (object) ['result' => (object) [
                'url' => 'https://ik.imagekit.io/snad/custom/path/portfolio/x.jpg',
                'fileId' => 'file_xyz',
            ]];
        });

    $service = new ImageKitService($sdk);
    $service->upload(UploadedFile::fake()->image('design.jpg'), 'portfolio');

    expect($captured['folder'])->toBe('/custom/path/portfolio');
});

it('strips slashes from the configured prefix and the collection', function () {
    config()->set('imagekit.folder_prefix', '/nidlo/staging/');

    $captured = [];
    $sdk = Mockery::mock(ImageKit::class);
    $sdk->shouldReceive('uploadFile')
        ->once()
        ->andReturnUsing(function (array $params) use (&$captured) {
            $captured = $params;

            return (object) ['result' => (object) [
                'url' => 'https://ik.imagekit.io/snad/nidlo/staging/reviews/y.jpg',
                'fileId' => 'file_def',
            ]];
        });

    $service = new ImageKitService($sdk);
    $service->upload(UploadedFile::fake()->image('review.jpg'), '/reviews/');

    expect($captured['folder'])->toBe('/nidlo/staging/reviews');
});
