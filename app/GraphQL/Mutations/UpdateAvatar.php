<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\User;
use App\Services\Media\CloudinaryService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;

final readonly class UpdateAvatar
{
    public function __construct(
        private CloudinaryService $cloudinaryService,
    ) {}

    /**
     * @param  array{}  $_
     * @param  array{file: UploadedFile}  $args
     */
    public function __invoke(mixed $_, array $args): User
    {
        $user = Auth::user();

        $result = $this->cloudinaryService->upload($args['file'], 'avatars');

        // Delete the old avatar from Cloudinary if it exists
        if ($user->avatar_public_id) {
            $this->cloudinaryService->delete($user->avatar_public_id);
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
