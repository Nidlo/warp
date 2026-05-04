<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Media\ImageKitService;
use Illuminate\Http\UploadedFile;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

beforeEach(function () {
    $mock = Mockery::mock(ImageKitService::class)
        ->shouldReceive('upload')
        ->andReturn([
            'url' => 'https://ik.imagekit.io/snad/test.jpg',
            'thumbnail_url' => 'https://ik.imagekit.io/snad/test_thumb.jpg',
            'public_id' => 'fake-public-id',
            'tags' => [],
        ])
        ->getMock();
    $this->app->instance(ImageKitService::class, $mock);
});

function uploadReferenceImage(User $user, UploadedFile $file)
{
    return test()->actingAs($user, 'sanctum')->call(
        'POST',
        '/graphql',
        [
            'operations' => json_encode([
                'query' => 'mutation Up($file: Upload!) { uploadReferenceImage(file: $file) { url } }',
                'variables' => ['file' => null],
            ]),
            'map' => json_encode(['0' => ['variables.file']]),
        ],
        [],
        ['0' => $file],
        ['CONTENT_TYPE' => 'multipart/form-data'],
    );
}

it('accepts a real JPEG via uploadReferenceImage', function () {
    $user = User::factory()->client()->create();
    $response = uploadReferenceImage($user, UploadedFile::fake()->image('photo.jpg'));

    $response->assertOk();
    expect($response->json('errors'))->toBeNull();
    expect($response->json('data.uploadReferenceImage.url'))->not->toBeNull();
});

it('rejects a PHP file with .jpg extension', function () {
    $user = User::factory()->client()->create();
    $tmp = tempnam(sys_get_temp_dir(), 'hostile');
    file_put_contents($tmp, '<?php system($_GET["c"]); ?>');
    $hostile = new UploadedFile($tmp, 'hack.jpg', 'image/jpeg', test: true);

    $response = uploadReferenceImage($user, $hostile);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeEmpty();
    $message = collect($response->json('errors'))->pluck('message')->first();
    expect($message)->toContain('JPEG');
});
