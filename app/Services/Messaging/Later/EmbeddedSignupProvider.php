<?php

declare(strict_types=1);

namespace App\Services\Messaging\Later;

use App\Models\User;

/**
 * Connects a designer's own WhatsApp Business number to Nidlo through Meta
 * Embedded Signup, so updates go out from their number. Off until
 * `messaging.features.whatsapp_coexistence` is on.
 */
interface EmbeddedSignupProvider
{
    /**
     * The URL that opens Meta's signup popup for this designer.
     */
    public function signupUrl(User $designer): string;

    /**
     * Exchange the code Meta returns for the designer's number and token.
     */
    public function complete(User $designer, string $code): void;

    public function disconnect(User $designer): void;
}
