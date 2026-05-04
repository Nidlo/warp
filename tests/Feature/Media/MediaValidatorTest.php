<?php

declare(strict_types=1);

use App\Services\Media\MediaValidator;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->validator = new MediaValidator;
});

/**
 * Build an UploadedFile that LOOKS like an image (extension + claimed mime
 * only) but has non-image content. This is what an attacker submits.
 */
function fakeFakeImage(string $name, string $content = '<?php echo "pwned"; ?>'): UploadedFile
{
    $tmp = tempnam(sys_get_temp_dir(), 'mvfake');
    file_put_contents($tmp, $content);

    return new UploadedFile($tmp, $name, 'image/jpeg', test: true);
}

it('accepts a real PNG', function () {
    $this->validator->validateImage(UploadedFile::fake()->image('photo.png'));
})->throwsNoExceptions();

it('accepts a real JPEG', function () {
    $this->validator->validateImage(UploadedFile::fake()->image('photo.jpg'));
})->throwsNoExceptions();

it('rejects a PHP file with .jpg extension (hostile upload)', function () {
    $hostile = fakeFakeImage('hack.jpg', '<?php system($_GET["c"]); ?>');
    $this->validator->validateImage($hostile);
})->throws(ValidationException::class);

it('rejects a text file with .png extension', function () {
    $hostile = fakeFakeImage('readme.png', "this is plain text\n");
    $this->validator->validateImage($hostile);
})->throws(ValidationException::class);

it('rejects a PDF when validating an image-only upload', function () {
    $tmp = tempnam(sys_get_temp_dir(), 'pdf');
    file_put_contents($tmp, "%PDF-1.4\n%EOF");
    $pdf = new UploadedFile($tmp, 'doc.pdf', 'application/pdf', test: true);
    $this->validator->validateImage($pdf);
})->throws(ValidationException::class);

it('accepts a PDF when validating a document upload', function () {
    $tmp = tempnam(sys_get_temp_dir(), 'pdf');
    file_put_contents($tmp, "%PDF-1.4\n%EOF");
    $pdf = new UploadedFile($tmp, 'id.pdf', 'application/pdf', test: true);
    $this->validator->validateDocument($pdf);
})->throwsNoExceptions();

it('rejects an image larger than the 10 MB cap', function () {
    // The fake() helper takes a kilobyte size; pass enough KB to cross 10MB.
    $oversize = UploadedFile::fake()->create('big.jpg', 11_000, 'image/jpeg');
    $this->validator->validateImage($oversize);
})->throws(ValidationException::class);
