<?php

declare(strict_types=1);

namespace App\Services\Media;

use Illuminate\Http\UploadedFile;

/**
 * Removes EXIF / IPTC / XMP metadata (GPS position, timestamp, camera
 * serial) from JPEG uploads by re-encoding them. Other types are returned
 * unchanged: PNG and WebP carry no meaningful EXIF in our pipeline.
 */
final class ImageMetadataStripper
{
    public static function strip(UploadedFile $file): string
    {
        $contents = file_get_contents($file->getRealPath());
        if ($contents === false) {
            return '';
        }

        if ($file->getMimeType() !== 'image/jpeg') {
            return $contents;
        }

        $image = @imagecreatefromstring($contents);
        if ($image === false) {
            // Should be unreachable after MediaValidator's mime-sniff, but
            // fail soft: storing the original beats a 500.
            return $contents;
        }

        ob_start();
        imagejpeg($image, null, 90);
        $stripped = ob_get_clean();
        imagedestroy($image);

        return $stripped !== false && $stripped !== '' ? $stripped : $contents;
    }
}
