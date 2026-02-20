<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Services\Auth\OtpService;
use GraphQL\Error\Error;

final readonly class RequestOtp
{
    public function __construct(
        private OtpService $otpService,
    ) {}

    /**
     * @param  array{}  $args
     * @return array{success: bool, message: string}
     */
    public function __invoke(mixed $root, array $args): array
    {
        $phone = trim($args['phone']);

        if (! $this->isValidGhanaPhone($phone)) {
            throw new Error('Please enter a valid Ghana phone number.');
        }

        return $this->otpService->requestOtp($phone);
    }

    private function isValidGhanaPhone(string $phone): bool
    {
        $phone = preg_replace('/[\s\-()]/', '', $phone) ?? $phone;

        // +233XXXXXXXXX or 0XXXXXXXXX or 233XXXXXXXXX
        return (bool) preg_match('/^(\+?233|0)\d{9}$/', $phone);
    }
}
