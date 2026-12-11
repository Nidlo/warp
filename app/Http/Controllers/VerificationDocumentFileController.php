<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\VerificationDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams a privately stored identity document. The route is signed, so a
 * leaked URL expires within minutes, and only the document's owner or an
 * admin allowed to review verifications may read it.
 */
class VerificationDocumentFileController extends Controller
{
    public function __invoke(Request $request, VerificationDocument $document): StreamedResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        $allowed = $user !== null
            && ($document->user_id === $user->id || $user->can('verification.view'));

        if (! $allowed || ! $document->isPrivate()) {
            abort(404);
        }

        $disk = Storage::disk(VerificationDocument::PRIVATE_DISK);
        if (! $disk->exists($document->document_public_id)) {
            abort(404);
        }

        return $disk->response(
            $document->document_public_id,
            null,
            ['Cache-Control' => 'private, no-store'],
        );
    }
}
