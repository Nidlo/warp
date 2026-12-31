<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Enums\PayoutStatus;
use App\Models\Payout;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;

class MyPayouts
{
    public function __invoke(mixed $root, array $args): LengthAwarePaginator
    {
        $query = Payout::where('designer_id', Auth::id())
            ->personal()
            ->orderBy('created_at', 'desc');

        if (isset($args['status'])) {
            $status = PayoutStatus::tryFrom($args['status']);
            if ($status !== null) {
                $query->where('status', $status);
            }
        }

        return $query->paginate(
            perPage: $args['first'] ?? 20,
            page: $args['page'] ?? 1,
        );
    }
}
