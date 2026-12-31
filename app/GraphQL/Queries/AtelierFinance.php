<?php

declare(strict_types=1);

namespace App\GraphQL\Queries;

use App\Enums\AtelierFinanceList;
use App\Models\User;
use App\Services\Atelier\AtelierFinanceService;
use App\Services\Atelier\AtelierService;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;

final readonly class AtelierFinance
{
    public function __construct(
        private AtelierService $ateliers,
        private AtelierFinanceService $finance,
    ) {}

    /**
     * @param  array{atelierId: string, from: CarbonInterface, to: CarbonInterface}  $args
     * @return list<array<string, mixed>>
     */
    public function totals(mixed $root, array $args): array
    {
        $viewer = $this->viewer();

        return $this->finance->totals(
            $this->ateliers->forMember($args['atelierId'], $viewer),
            $viewer,
            $args['from'],
            $args['to'],
        );
    }

    /**
     * @param  array{atelierId: string, from: CarbonInterface, to: CarbonInterface, list: string, page: int}  $args
     * @return array<string, mixed>
     */
    public function entries(mixed $root, array $args): array
    {
        $viewer = $this->viewer();

        return $this->finance->entries(
            $this->ateliers->forMember($args['atelierId'], $viewer),
            $viewer,
            $args['from'],
            $args['to'],
            AtelierFinanceList::from($args['list']),
            $args['page'],
        );
    }

    private function viewer(): User
    {
        /** @var User $viewer */
        $viewer = Auth::user();

        return $viewer;
    }
}
