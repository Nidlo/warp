<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Models\StageTemplate;
use App\Models\User;
use App\Services\Order\StageTemplateService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;

final readonly class StageTemplateMutations
{
    public function __construct(private StageTemplateService $templates) {}

    /**
     * @param  array{atelierId?: string|null}  $args
     * @return Collection<int, StageTemplate>
     */
    public function list(mixed $root, array $args): Collection
    {
        return $this->templates->listFor($this->viewer(), $args['atelierId'] ?? null);
    }

    /**
     * @param  array{atelierId?: string|null, input: array{name: string, steps: list<array{name: string, mapsTo: string}>}}  $args
     */
    public function create(mixed $root, array $args): StageTemplate
    {
        return $this->templates->create($this->viewer(), $args['atelierId'] ?? null, $args['input']);
    }

    /**
     * @param  array{id: string, input: array{name: string, steps: list<array{name: string, mapsTo: string}>}}  $args
     */
    public function update(mixed $root, array $args): StageTemplate
    {
        return $this->templates->update($this->viewer(), $args['id'], $args['input']);
    }

    /**
     * @param  array{id: string}  $args
     */
    public function delete(mixed $root, array $args): bool
    {
        $this->templates->delete($this->viewer(), $args['id']);

        return true;
    }

    /**
     * @param  array{atelierId?: string|null, templateId?: string|null}  $args
     */
    public function setDefault(mixed $root, array $args): bool
    {
        $this->templates->setDefault($this->viewer(), $args['atelierId'] ?? null, $args['templateId'] ?? null);

        return true;
    }

    private function viewer(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
