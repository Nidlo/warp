<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\AiPhotoConsent;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;

/**
 * Records the user's consent, given in the dialog shown right before an AI
 * body scan, to send that scan's photo to the AI measurer. The wording
 * version comes from config, never from the client.
 */
final readonly class GrantAiPhotoConsent
{
    public function __invoke(mixed $root, array $args): AiPhotoConsent
    {
        /** @var User $user */
        $user = Auth::user();

        return AiPhotoConsent::query()->create([
            'user_id' => $user->id,
            'consent_version' => (string) config('legal.ai_photo_consent_version'),
            'ip' => Request::ip(),
        ]);
    }
}
