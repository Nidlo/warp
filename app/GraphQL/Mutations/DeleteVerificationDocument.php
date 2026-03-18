<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Enums\DocumentStatus;
use App\Models\VerificationDocument;
use App\Services\Media\ImageKitService;
use Illuminate\Support\Facades\Auth;

final readonly class DeleteVerificationDocument
{
    public function __construct(
        private ImageKitService $imageKitService,
    ) {}

    /**
     * @param  array{id: string}  $args
     */
    public function __invoke(mixed $_, array $args): bool
    {
        $user = Auth::user();

        $document = VerificationDocument::where('user_id', $user->id)
            ->where('id', $args['id'])
            ->firstOrFail();

        if ($document->status !== DocumentStatus::Pending) {
            throw new \RuntimeException('Only pending documents can be deleted.');
        }

        if ($document->document_public_id) {
            $this->imageKitService->delete($document->document_public_id);
        }

        return $document->delete();
    }
}
