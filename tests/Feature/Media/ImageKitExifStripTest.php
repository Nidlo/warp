<?php

declare(strict_types=1);

use App\Services\Media\ImageKitService;

/**
 * Pre-launch privacy gate (BE-M7): every JPEG that lands in ImageKit must
 * have its EXIF / GPS / timestamp metadata stripped server-side BEFORE
 * upload - defense-in-depth even though ImageKit's delivery transformations
 * also strip on the wire. The original asset in their bucket must be clean.
 */

/**
 * Build a real JPEG temp file with EXIF metadata embedded and return an
 * UploadedFile pointing at it. Uses GD + a manual APP1 segment because the
 * exif PHP extension is read-only and not always available in test envs.
 */
function jpegWithFakeExif(): \Illuminate\Http\UploadedFile
{
    // 1x1 white JPEG (smallest possible) - built fresh, no EXIF yet.
    $img = imagecreatetruecolor(1, 1);
    imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
    ob_start();
    imagejpeg($img, null, 90);
    $jpeg = ob_get_clean();
    imagedestroy($img);

    // Splice an APP1 marker (EXIF segment) after the SOI (0xFFD8). The
    // payload contains the canonical "Exif\0\0" header + a recognizable
    // magic string so we can grep for it in the stripped output.
    $marker = "\xFF\xE1";              // APP1
    $payload = "Exif\x00\x00".str_repeat('LEAK_GPS_DATA__', 32);
    $length = pack('n', strlen($payload) + 2);
    $segment = $marker.$length.$payload;

    $withExif = substr($jpeg, 0, 2).$segment.substr($jpeg, 2);

    $tmp = tempnam(sys_get_temp_dir(), 'exif').'.jpg';
    file_put_contents($tmp, $withExif);

    return new \Illuminate\Http\UploadedFile($tmp, 'photo.jpg', 'image/jpeg', test: true);
}

it('strips EXIF metadata from JPEG uploads (BE-M7)', function () {
    $upload = jpegWithFakeExif();

    // Sanity: the source file actually contains the marker we want stripped.
    expect(file_get_contents($upload->getRealPath()))->toContain('LEAK_GPS_DATA__');

    // Reach the private method via reflection - we want to assert behaviour
    // independent of whether the ImageKit SDK is bound.
    $svc = new ImageKitService(imageKit: null);
    $reflection = new ReflectionClass($svc);
    $method = $reflection->getMethod('stripExif');
    $method->setAccessible(true);
    $stripped = $method->invoke($svc, $upload);

    expect($stripped)->not->toContain('LEAK_GPS_DATA__');
    // It's still a valid JPEG (starts with SOI marker).
    expect(substr($stripped, 0, 2))->toBe("\xFF\xD8");
});

it('passes PNG and WebP through unchanged (no EXIF in our pipeline)', function () {
    $svc = new ImageKitService(imageKit: null);
    $reflection = new ReflectionClass($svc);
    $method = $reflection->getMethod('stripExif');
    $method->setAccessible(true);

    $png = \Illuminate\Http\UploadedFile::fake()->image('clean.png', 1, 1);
    $original = file_get_contents($png->getRealPath());

    expect($method->invoke($svc, $png))->toBe($original);
});
