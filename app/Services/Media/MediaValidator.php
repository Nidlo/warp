<?php

declare(strict_types=1);

namespace App\Services\Media;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Server-side mime-sniff + size guard for uploads. Closes audit H10:
 * client-side `accept="image/*"` and JS-side checks are bypassable, so the
 * server can't trust the request's claimed Content-Type. PHP's `finfo`
 * extension (used by `UploadedFile::getMimeType()`) reads the file's magic
 * bytes, which can't be spoofed without actually crafting a polyglot.
 *
 * Centralised so every upload mutation goes through the same gate; adding a
 * new upload path means calling one of these helpers, not re-deriving the
 * allowlist.
 */
final class MediaValidator
{
    /**
     * Mime types we accept for plain images (avatar, portfolio, references,
     * chat photos, review photos). Stays narrow on purpose — gif / svg open
     * separate vectors (animation flicker, embedded JS).
     */
    public const IMAGE_MIME_ALLOWLIST = [
        'image/jpeg',
        'image/png',
        'image/webp',
        // QA-BE-MEDIA-005 — iPhone camera default since iOS 11. ImageKit
        // auto-converts HEIC → JPEG on upload, but we'd reject the file
        // at the validator before it ever reached ImageKit. Allowing
        // both registered IANA spellings.
        'image/heic',
        'image/heif',
    ];

    /**
     * Mime types we accept for verification documents — images PLUS PDF, since
     * Ghana ID / business registration scans frequently arrive as PDFs.
     */
    public const DOCUMENT_MIME_ALLOWLIST = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/heic',
        'image/heif',
        'application/pdf',
    ];

    public const IMAGE_MAX_BYTES = 10 * 1024 * 1024; // 10 MB

    public const DOCUMENT_MAX_BYTES = 15 * 1024 * 1024; // 15 MB — PDFs run larger

    /**
     * Validate that the upload is a real image of an accepted format and is
     * under the size cap. Throws `ValidationException` with a user-friendly
     * message on failure.
     */
    public function validateImage(UploadedFile $file, string $field = 'file'): void
    {
        $this->validate(
            $file,
            $field,
            self::IMAGE_MIME_ALLOWLIST,
            self::IMAGE_MAX_BYTES,
            'Only JPEG, PNG, and WebP images are accepted.',
            'Image must be under 10 MB.',
        );
    }

    /**
     * Validate a verification document upload (image OR PDF, slightly larger
     * size cap).
     */
    public function validateDocument(UploadedFile $file, string $field = 'file'): void
    {
        $this->validate(
            $file,
            $field,
            self::DOCUMENT_MIME_ALLOWLIST,
            self::DOCUMENT_MAX_BYTES,
            'Only JPEG, PNG, WebP, or PDF files are accepted.',
            'Document must be under 15 MB.',
        );
    }

    /**
     * @param  list<string>  $allowedMimes
     */
    private function validate(
        UploadedFile $file,
        string $field,
        array $allowedMimes,
        int $maxBytes,
        string $mimeMessage,
        string $sizeMessage,
    ): void {
        if (! $file->isValid()) {
            throw ValidationException::withMessages([
                $field => ['The upload failed. Try again.'],
            ]);
        }

        // `getMimeType()` calls finfo internally, reading the file's magic
        // bytes rather than trusting the request header / extension.
        $detectedMime = $file->getMimeType();
        if (! in_array($detectedMime, $allowedMimes, true)) {
            throw ValidationException::withMessages([
                $field => [$mimeMessage],
            ]);
        }

        if ($file->getSize() > $maxBytes) {
            throw ValidationException::withMessages([
                $field => [$sizeMessage],
            ]);
        }
    }
}
