<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\VerificationDocument;
use App\Services\Media\ImageKitService;
use App\Services\Media\ImageMetadataStripper;
use App\Services\Media\MediaValidator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final readonly class UploadVerificationDocument
{
    public function __construct(
        private ImageKitService $imageKitService,
        private MediaValidator $validator,
    ) {}

    /**
     * @param  array{file: UploadedFile, type: string}  $args
     */
    public function __invoke(mixed $_, array $args): VerificationDocument
    {
        $user = Auth::user();

        $type = DocumentType::tryFrom($args['type']);

        if (! $type) {
            throw ValidationException::withMessages([
                'type' => ['Invalid document type.'],
            ]);
        }

        // Documents accept PDF in addition to images.
        $this->validator->validateDocument($args['file']);

        // Dedup: if this user already submitted the exact same file
        // for this document type, return the existing record. Avoids a
        // pointless ImageKit upload + duplicate row when a reviewer
        // hasn't acted yet and the user re-submits the same doc.
        $hash = hash_file('sha256', $args['file']->getRealPath());
        $existing = VerificationDocument::query()
            ->where('user_id', $user->id)
            ->where('type', $type)
            ->where('document_file_hash', $hash)
            ->first();
        if ($existing !== null) {
            return $existing;
        }

        // Replace-cleanup: a user re-uploading for a type that already
        // has a pending/rejected row means the old attempt is obsolete.
        // Drop the row AND release its ImageKit asset; without this the
        // reviewer queue grows duplicates and the asset leaks. Approved
        // rows are the audit trail, so they stay - the new upload sits
        // alongside as a fresh pending submission.
        $obsolete = VerificationDocument::query()
            ->where('user_id', $user->id)
            ->where('type', $type)
            ->whereIn('status', [DocumentStatus::Pending, DocumentStatus::Rejected])
            ->get();

        // Identity documents never go to the public CDN: they are stored on
        // the private disk (images stripped of GPS / camera metadata) and
        // viewed only through short-lived signed URLs.
        $path = $this->storePrivately($args['file'], (string) $user->id);

        return DB::transaction(function () use ($user, $type, $hash, $path, $obsolete) {
            foreach ($obsolete as $stale) {
                $this->deleteStoredFile($stale);
                $stale->delete();
            }

            return VerificationDocument::create([
                'user_id' => $user->id,
                'type' => $type,
                'document_url' => null,
                'document_public_id' => $path,
                'document_file_hash' => $hash,
                'status' => DocumentStatus::Pending,
            ]);
        });
    }

    private function storePrivately(UploadedFile $file, string $userId): string
    {
        if (str_starts_with((string) $file->getMimeType(), 'image/')) {
            ['bytes' => $bytes, 'extension' => $extension] = ImageMetadataStripper::clean($file);
        } else {
            $bytes = (string) file_get_contents($file->getRealPath());
            $extension = $file->guessExtension() ?: 'bin';
        }
        $path = "verification/{$userId}/".bin2hex(random_bytes(16)).".{$extension}";

        Storage::disk(VerificationDocument::PRIVATE_DISK)->put($path, $bytes);

        return $path;
    }

    private function deleteStoredFile(VerificationDocument $document): void
    {
        if (! $document->document_public_id) {
            return;
        }

        if ($document->isPrivate()) {
            Storage::disk(VerificationDocument::PRIVATE_DISK)->delete($document->document_public_id);
        } else {
            $this->imageKitService->delete($document->document_public_id);
        }
    }
}
