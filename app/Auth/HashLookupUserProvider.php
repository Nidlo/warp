<?php

declare(strict_types=1);

namespace App\Auth;

use App\Services\Security\PiiLookupService;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * EloquentUserProvider variant that knows about hash-and-lookup
 * columns. Replaces the stock provider so Filament's login flow,
 * password resets, and any other Auth::attempt(['email' => ...])
 * keep working after Inc 1D encrypted users.phone / users.email
 * (the cast is non-deterministic, so the plaintext columns can
 * never be matched directly).
 *
 * Recognises 'email' and 'phone' credential keys and rewrites
 * them to 'email_hash' / 'phone_hash' with the appropriate
 * normalised input passed through PiiLookupService. Every other
 * credential key (password, remember_token, etc.) flows through
 * to the parent provider untouched.
 */
final class HashLookupUserProvider extends EloquentUserProvider
{
    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials): ?Authenticatable
    {
        if (empty($credentials)
            || (count($credentials) === 1 && array_key_exists('password', $credentials))
        ) {
            return null;
        }

        $rewritten = $this->rewriteHashCredentials($credentials);

        return parent::retrieveByCredentials($rewritten);
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return array<string, mixed>
     */
    private function rewriteHashCredentials(array $credentials): array
    {
        $lookup = app(PiiLookupService::class);

        if (isset($credentials['email']) && is_string($credentials['email']) && $credentials['email'] !== '') {
            $normalised = mb_strtolower(trim($credentials['email']));
            $credentials['email_hash'] = $lookup->forEmail($normalised);
            unset($credentials['email']);
        }
        if (isset($credentials['phone']) && is_string($credentials['phone']) && $credentials['phone'] !== '') {
            $credentials['phone_hash'] = $lookup->forPhone($credentials['phone']);
            unset($credentials['phone']);
        }

        return $credentials;
    }
}
