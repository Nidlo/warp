<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

final class LegalVersions
{
    /**
     * @return array{termsVersion: string, privacyVersion: string}
     */
    public function __invoke(): array
    {
        return [
            'termsVersion' => (string) config('legal.terms_version'),
            'privacyVersion' => (string) config('legal.privacy_version'),
        ];
    }
}
