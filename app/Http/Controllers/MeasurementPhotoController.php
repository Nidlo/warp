<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Measurement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves measurement photos that live on the 'local' disk. The route is
 * signed (`signed` middleware) so a stolen URL expires after the TTL set
 * in `config/measurements.php`. Only the photo's owner can read it.
 *
 * Cloud disks (ImageKit, Backblaze) bypass this controller — the resolver
 * returns their URL directly.
 */
class MeasurementPhotoController extends Controller
{
    public function __invoke(Request $request, Measurement $measurement): StreamedResponse
    {
        $user = $request->user();
        if (! $user || $measurement->user_id !== $user->id) {
            abort(404);
        }

        if ($measurement->photo_disk !== 'local' || ! $measurement->photo_public_id) {
            abort(404);
        }

        $disk = Storage::disk((string) config('measurements.local_disk', 'local'));

        if (! $disk->exists($measurement->photo_public_id)) {
            abort(404);
        }

        return $disk->response(
            $measurement->photo_public_id,
            null,
            ['Cache-Control' => 'private, max-age=300'],
        );
    }
}
