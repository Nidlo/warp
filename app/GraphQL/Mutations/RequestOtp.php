<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Services\Auth\OtpService;
use App\Services\Auth\PhoneValidationService;
use GraphQL\Error\Error;

final readonly class RequestOtp
{
    public function __construct(
        private OtpService $otpService,
        private PhoneValidationService $phoneValidation,
    ) {}

    /**
     * @param  array{}  $args
     * @return array{success: bool, message: string}
     */
    public function __invoke(mixed $root, array $args): array
    {
        $phone = trim($args['phone']);

        if (! $this->phoneValidation->isValid($phone)) {
            throw new Error('Please enter a valid phone number for an active country.');
        }

        return $this->otpService->requestOtp($phone);
    }
}
