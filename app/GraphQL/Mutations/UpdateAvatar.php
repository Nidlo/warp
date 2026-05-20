<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use App\Services\Media\ImageKitService;
use App\Services\Media\MediaValidator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;

final readonly class UpdateAvatar
{
    public function __construct(
        private ImageKitService $imageKitService,
        private MediaValidator $validator,
    ) {}

    /**
     * @param  array{}  $_
     * @param  array{file: UploadedFile}  $args
     */
    public function __invoke(mixed $_, array $args): User
    {
        $user = Auth::user();

        $this->validator->validateImage($args['file']);

        // Dedup: hash the raw bytes once, before any re-encoding. If
        // the user is uploading the same file they already have, skip
        // the ImageKit upload + delete cycle and hand back the current
        // avatar. Saves an upload, a delete, and a CDN object.
        $hash = hash_file('sha256', $args['file']->getRealPath());
        if ($hash === $user->avatar_file_hash && $user->avatar_url !== null) {
            return $user;
        }

        $result = $this->imageKitService->upload($args['file'], 'avatars');

        // Delete the old avatar from ImageKit if it exists
        if ($user->avatar_public_id) {
            $this->imageKitService->delete($user->avatar_public_id);
        }

        $user->update([
            'avatar_url' => $result['url'],
            'avatar_public_id' => $result['public_id'],
            'avatar_file_hash' => $hash,
        ]);

        if ($user->isDesigner() && $user->designerProfile) {
            $user->designerProfile->recalculateCompleteness();
        }

        return $user->refresh();
    }
}
