<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\VerificationDocument;
use App\Services\Media\ImageKitService;
use App\Services\Media\MediaValidator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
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

        $result = $this->imageKitService->upload($args['file'], 'verification');

        return VerificationDocument::create([
            'user_id' => $user->id,
            'type' => $type,
            'document_url' => $result['url'],
            'document_public_id' => $result['public_id'],
            'document_file_hash' => $hash,
            'status' => DocumentStatus::Pending,
        ]);
    }
}
