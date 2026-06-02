<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

final readonly class SearchClients
{
    /**
     * Return a uniform list of client search rows for the calling designer.
     *
     * Two row kinds are unioned together, then trimmed to the designer's
     * own data so this resolver can never act as a phone-book exfiltration
     * tool (audit BE-C9):
     *
     *  - kind = "user": rows backed by a real users record where the
     *    designer has a prior order with client_id set.
     *  - kind = "walkin": rows projected from this designer's own orders
     *    where client_id is null (the designer parked just a phone/email
     *    and the contact never signed up). Lets the designer find their
     *    past walk-ins which the linked-user branch alone misses.
     *
     * @param  array{query: string, first?: int}  $args
     * @return array<int, array<string, mixed>>
     */
    public function __invoke(mixed $root, array $args): array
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
            return [];
        }

        $linked = $this->searchLinkedUsers($user, $search, $limit);
        $walkins = $this->searchWalkIns($user, $search, $limit);

        // De-dup: a walk-in whose parked phone/email now matches a linked
        // row (the contact signed up but the order wasn't claimed yet)
        // shouldn't double up. Linked beats walk-in.
        $linkedPhones = array_filter(array_column($linked, 'phone'));
        $linkedEmails = array_filter(array_map(
            static fn (?string $e): ?string => $e !== null ? mb_strtolower($e) : null,
            array_column($linked, 'email'),
        ));

        $walkins = array_values(array_filter(
            $walkins,
            static function (array $row) use ($linkedPhones, $linkedEmails): bool {
                if ($row['pendingPhone'] !== null && in_array($row['pendingPhone'], $linkedPhones, true)) {
                    return false;
                }
                if ($row['pendingEmail'] !== null && in_array(mb_strtolower($row['pendingEmail']), $linkedEmails, true)) {
                    return false;
                }

                return true;
            },
        ));

        return array_slice(array_merge($linked, $walkins), 0, $limit);
    }

    /**
     * Linked-user branch: real users this designer has worked with before.
     *
     * @return array<int, array<string, mixed>>
     */
    private function searchLinkedUsers(User $user, string $search, int $limit): array
    {
        return User::query()
            ->where('id', '!=', $user->id)
            ->whereIn('id', function ($sub) use ($user) {
                $sub->select('client_id')
                    ->from('orders')
                    ->where('designer_id', $user->id)
                    ->whereNotNull('client_id');
            })
            ->where(function ($q) use ($search) {
                // Phone + email are encrypted at rest after Inc 1D - the
                // ciphertext is non-deterministic so substring search no
                // longer works against either column. Exact-match the
                // search term as a phone (when it parses as E.164) or as
                // an email; fall back to name substring otherwise.
                $lookup = app(\App\Services\Security\PiiLookupService::class);
                $trimmed = trim($search);

                if ($trimmed !== '' && str_starts_with($trimmed, '+')) {
                    $q->orWhere('phone_hash', $lookup->forPhone($trimmed));
                }
                if (filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false) {
                    $q->orWhere('email_hash', $lookup->forEmail(mb_strtolower($trimmed)));
                }

                $q->orWhere('first_name', 'ILIKE', "%{$search}%")
                    ->orWhere('last_name', 'ILIKE', "%{$search}%")
                    ->orWhereRaw(
                        "CONCAT(first_name, ' ', last_name) ILIKE ?",
                        ["%{$search}%"]
                    );
            })
            ->orderBy('first_name')
            ->limit($limit)
            ->get()
            ->map(static fn (User $u): array => [
                'id' => $u->id,
                'kind' => 'user',
                // getAttribute() over $u->full_name so the Eloquent
                // accessor goes through the public interface phpstan can
                // see, instead of tripping property.notFound on the
                // magic-attribute accessor.
                'fullName' => $u->getAttribute('full_name'),
                'phone' => $u->phone,
                'email' => $u->email,
                'avatarUrl' => $u->getAttribute('avatar_url'),
                'city' => $u->city,
                'pendingPhone' => null,
                'pendingEmail' => null,
            ])
            ->all();
    }

    /**
     * Walk-in branch: this designer's own orders where no users record
     * exists yet. One row per distinct (client_phone, client_email, name)
     * tuple - the same phone can show up across many orders, the search
     * should collapse them into a single result.
     *
     * @return array<int, array<string, mixed>>
     */
    private function searchWalkIns(User $user, string $search, int $limit): array
    {
        return Order::query()
            ->where('designer_id', $user->id)
            ->whereNull('client_id')
            ->where(function ($q) use ($search) {
                $q->where('client_phone', 'ILIKE', "%{$search}%")
                    ->orWhere('client_email', 'ILIKE', "%{$search}%")
                    ->orWhere('client_name', 'ILIKE', "%{$search}%");
            })
            ->orderByDesc('created_at')
            ->get(['client_phone', 'client_email', 'client_name'])
            ->unique(static fn (Order $o): string => ($o->client_phone ?? '').'|'.mb_strtolower($o->client_email ?? '').'|'.($o->client_name ?? ''))
            ->take($limit)
            ->map(static fn (Order $o): array => [
                'id' => null,
                'kind' => 'walkin',
                'fullName' => $o->client_name,
                'phone' => $o->client_phone,
                'email' => $o->client_email,
                'avatarUrl' => null,
                'city' => null,
                'pendingPhone' => $o->client_phone,
                'pendingEmail' => $o->client_email,
            ])
            ->values()
            ->all();
    }
}
