<?php

declare(strict_types=1);

use App\Services\Security\EnvelopeEncryptionService;
use App\Services\Security\FileKekProvider;

beforeEach(function (): void {
    $this->tmpDir = sys_get_temp_dir().'/nidlo-kek-test-'.bin2hex(random_bytes(4));
    mkdir($this->tmpDir);
});

afterEach(function (): void {
    array_map('unlink', glob($this->tmpDir.'/*') ?: []);
    @rmdir($this->tmpDir);
});

it('reads exactly 32 raw bytes from the configured path', function (): void {
    $path = $this->tmpDir.'/kek.bin';
    $bytes = random_bytes(32);
    file_put_contents($path, $bytes);

    $provider = new FileKekProvider($path);

    expect($provider->key())->toBe($bytes)
        ->and(strlen($provider->key()))->toBe(32);
});

it('caches the file read so the disk is hit at most once per request', function (): void {
    $path = $this->tmpDir.'/kek.bin';
    file_put_contents($path, random_bytes(32));

    $provider = new FileKekProvider($path);
    $first = $provider->key();

    // Tampering with the file after the cache is hot should not change
    // what the provider returns. Confirms the second call uses the
    // in-memory copy.
    file_put_contents($path, random_bytes(32));

    expect($provider->key())->toBe($first);
});

it('throws when the path is empty', function (): void {
    $provider = new FileKekProvider('');

    expect(fn () => $provider->key())->toThrow(RuntimeException::class, 'ENCRYPTION_KEK_PATH');
});

it('throws when the file is missing', function (): void {
    $provider = new FileKekProvider($this->tmpDir.'/does-not-exist.bin');

    expect(fn () => $provider->key())->toThrow(RuntimeException::class, 'missing or unreadable');
});

it('throws when the file length is not exactly 32 bytes', function (): void {
    $tooShort = $this->tmpDir.'/short.bin';
    $tooLong = $this->tmpDir.'/long.bin';
    file_put_contents($tooShort, 'only 8 bytes');
    file_put_contents($tooLong, random_bytes(64));

    expect(fn () => (new FileKekProvider($tooShort))->key())
        ->toThrow(RuntimeException::class, 'must be exactly 32 bytes');
    expect(fn () => (new FileKekProvider($tooLong))->key())
        ->toThrow(RuntimeException::class, 'must be exactly 32 bytes');
});

it('is substitutable for AppKeyKekProvider: same bytes give the same KEK', function (): void {
    // The cross-provider substitution guarantee from KekProviderTest
    // also applies here. Two services wired with FileKekProviders
    // pointing at the same bytes must produce interchangeable
    // ciphertext. Asserted via reflection on kek() because the full
    // encrypt path requires the DEK table.
    $bytes = random_bytes(32);
    $path = $this->tmpDir.'/kek.bin';
    file_put_contents($path, $bytes);

    $a = new EnvelopeEncryptionService(new FileKekProvider($path));
    $b = new EnvelopeEncryptionService(new FileKekProvider($path));

    $kekA = (new ReflectionMethod($a, 'kek'))->invoke($a);
    $kekB = (new ReflectionMethod($b, 'kek'))->invoke($b);

    expect($kekA)->toBe($kekB)->and($kekA)->toBe($bytes);
});
