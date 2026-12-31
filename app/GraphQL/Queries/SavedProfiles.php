<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\Organization;
use App\Models\User;
use App\Services\Profile\DesignerCardData;
use App\Services\Profile\SavedProfileService;
use Illuminate\Support\Facades\Auth;

/** The viewer's own saved designers and ateliers. */
final readonly class SavedProfiles
{
    public function __construct(private SavedProfileService $saved) {}

    /**
     * @return array{designers: list<array<string, mixed>>, ateliers: list<Organization>}
     */
    public function __invoke(): array
    {
        /** @var User $user */
        $user = Auth::user();
        $list = $this->saved->list($user);

        return [
            'designers' => array_map(DesignerCardData::from(...), $list['designers']),
            'ateliers' => $list['ateliers'],
        ];
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        /** @var User $user */
        $user = Auth::user();

        return $this->saved->ids($user);
    }
}
