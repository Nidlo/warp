<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\User;
use App\Services\Notification\NotificationMatrix as Matrix;
use Illuminate\Support\Facades\Auth;

final readonly class NotificationMatrix
{
    public function __construct(private Matrix $matrix) {}

    /** @return array<string, mixed> */
    public function __invoke(mixed $root, array $args): array
    {
        /** @var User $user */
        $user = Auth::user();

        return $this->matrix->for($user);
    }
}
