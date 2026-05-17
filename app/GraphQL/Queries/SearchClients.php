<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class SearchClients
{
    /**
     * @param  array{query: string, first?: int}  $args
     * @return Collection<int, User>
     */
    public function __invoke(mixed $root, array $args): Collection
    {
        /** @var User $user */
        $user = Auth::user();

        if (! $user->isDesigner()) {
            throw ValidationException::withMessages([
                'authorization' => ['Only designers can search clients.'],
            ]);
        }

        $search = trim($args['query']);
        $limit = min($args['first'] ?? 10, 25);

        if (mb_strlen($search) < 2) {
            return collect();
        }

        // Scope to clients who already have an order with THIS designer -
        // the resolver previously ILIKE-searched the entire users table,
        // turning a designer login into a phone-book exfiltration tool
        // (audit BE-C9). External-payment-only clients (no order row yet)
        // are out of scope; if that ever matters, broaden via order
        // history not via opening the table.
        return User::query()
            ->where('id', '!=', $user->id)
            ->whereIn('id', function ($sub) use ($user) {
                $sub->select('client_id')
                    ->from('orders')
                    ->where('designer_id', $user->id)
                    ->whereNotNull('client_id');
            })
            ->where(function ($q) use ($search) {
                $q->where('phone', 'ILIKE', "%{$search}%")
                    ->orWhere('email', 'ILIKE', "%{$search}%")
                    ->orWhere('first_name', 'ILIKE', "%{$search}%")
                    ->orWhere('last_name', 'ILIKE', "%{$search}%")
                    ->orWhereRaw(
                        "CONCAT(first_name, ' ', last_name) ILIKE ?",
                        ["%{$search}%"]
                    );
            })
            ->orderBy('first_name')
            ->limit($limit)
            ->get();
    }
}
