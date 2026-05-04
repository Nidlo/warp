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

        $result = $this->imageKitService->upload($args['file'], 'avatars');

        // Delete the old avatar from ImageKit if it exists
        if ($user->avatar_public_id) {
            $this->imageKitService->delete($user->avatar_public_id);
        }

        $user->update([
            'avatar_url' => $result['url'],
            'avatar_public_id' => $result['public_id'],
        ]);

        if ($user->isDesigner() && $user->designerProfile) {
            $user->designerProfile->recalculateCompleteness();
        }

        return $user->refresh();
    }
}
