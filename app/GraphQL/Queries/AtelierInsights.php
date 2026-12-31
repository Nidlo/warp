<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Models\User;
use App\Services\Atelier\AtelierInsightsService;
use App\Services\Atelier\AtelierService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;

final readonly class AtelierInsights
{
    public function __construct(
        private AtelierService $ateliers,
        private AtelierInsightsService $insights,
    ) {}

    /**
     * @param  array{atelierId: string, from: CarbonInterface, to: CarbonInterface}  $args
     * @return list<array<string, mixed>>
     */
    public function __invoke(mixed $root, array $args): array
    {
        /** @var User $viewer */
        $viewer = Auth::user();

        return $this->insights->forRange(
            $this->ateliers->forMember($args['atelierId'], $viewer),
            $viewer,
            $args['from'],
            $args['to'],
        );
    }
}
