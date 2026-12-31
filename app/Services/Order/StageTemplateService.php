<?php

declare(strict_types=1);

namespace App\Services\Order;

use App\Enums\AtelierPermission;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Organization;
use App\Models\StageTemplate;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use GraphQL\Error\Error;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Designers' and ateliers' own production stages. Each stage maps to one
 * production status, in order, and every production status gets at least
 * one stage, so the status flow, the deposit check, the payment schedule
 * and the texts keep working unchanged. A template's stages are copied
 * onto an order when it is confirmed.
 */
final readonly class StageTemplateService
{
    public const COVERAGE = 'Give each of Fabric ready, Cutting, Sewing, Finishing and Ready at least one stage, in that order';

    public const STEP_COUNT = 'A template has 5 to 20 stages';

    public const STEP_NAME = 'Give each stage a name of up to 40 characters';

    public const TEMPLATE_NAME = 'Give the template a name of up to 60 characters';

    public const NO_PERMISSION = "You don't have permission to edit this atelier's stage templates";

    public const NOT_DESIGNER = 'Only designers can keep stage templates';

    public const NOT_FOUND = 'Stage template not found';

    /** @var list<OrderStatus> */
    public const PRODUCTION = [
        OrderStatus::FabricReady,
        OrderStatus::Cutting,
        OrderStatus::Sewing,
        OrderStatus::Finishing,
        OrderStatus::Ready,
    ];

    public function __construct(private AtelierService $ateliers) {}

    /**
     * The viewer's own templates, or an atelier's when an id is given.
     * Any atelier member can read the atelier's templates.
     *
     * @return Collection<int, StageTemplate>
     */
    public function listFor(User $viewer, ?string $atelierId): Collection
    {
        $query = StageTemplate::query()->with('steps')->orderBy('name');

        if ($atelierId !== null) {
            $atelier = $this->ateliers->forMember($atelierId, $viewer);

            return $query->where('organization_id', $atelier->id)->get();
        }

        return $query->where('user_id', $viewer->id)->get();
    }

    /**
     * @param  array{name: string, steps: list<array{name: string, mapsTo: string}>}  $input
     */
    public function create(User $actor, ?string $atelierId, array $input): StageTemplate
    {
        $owner = $this->ownerFor($actor, $atelierId);
        [$name, $steps] = $this->validated($input);

        return DB::transaction(function () use ($owner, $name, $steps): StageTemplate {
            $template = StageTemplate::create([...$owner, 'name' => $name, 'is_default' => false]);
            $template->steps()->createMany($steps);

            return $template->load('steps');
        });
    }

    /**
     * @param  array{name: string, steps: list<array{name: string, mapsTo: string}>}  $input
     */
    public function update(User $actor, string $id, array $input): StageTemplate
    {
        $template = $this->editable($actor, $id);
        [$name, $steps] = $this->validated($input);

        return DB::transaction(function () use ($template, $name, $steps): StageTemplate {
            $template->update(['name' => $name]);
            $template->steps()->delete();
            $template->steps()->createMany($steps);

            return $template->load('steps');
        });
    }

    public function delete(User $actor, string $id): void
    {
        $this->editable($actor, $id)->delete();
    }

    /** Make a template the default for new orders; null goes back to Nidlo's stages. */
    public function setDefault(User $actor, ?string $atelierId, ?string $templateId): void
    {
        $owner = $this->ownerFor($actor, $atelierId);
        $template = $templateId !== null ? $this->editable($actor, $templateId) : null;

        if ($template !== null && array_filter($owner) !== array_filter($template->only(['user_id', 'organization_id']))) {
            throw new Error(self::NOT_FOUND);
        }

        DB::transaction(function () use ($owner, $template): void {
            StageTemplate::query()->where(array_filter($owner))->lockForUpdate()->update(['is_default' => false]);
            $template?->update(['is_default' => true]);
        });
    }

    /**
     * Copy the owner's default stages onto a newly confirmed order: the
     * atelier's default for an atelier order, else the designer's own.
     * No default leaves the order on Nidlo's stages.
     */
    public function attachDefault(Order $order): void
    {
        if ($order->steps()->exists()) {
            return;
        }

        $template = StageTemplate::query()
            ->with('steps')
            ->where('is_default', true)
            ->where($order->organization_id !== null
                ? ['organization_id' => $order->organization_id]
                : ['user_id' => $order->designer_id])
            ->first();

        if ($template === null) {
            return;
        }

        $order->steps()->createMany($template->steps->map(fn ($step): array => [
            'name' => $step->name,
            'position' => $step->position,
            'maps_to' => $step->maps_to,
        ])->all());
    }

    /**
     * @return array{user_id: string|null, organization_id: string|null}
     */
    private function ownerFor(User $actor, ?string $atelierId): array
    {
        if ($atelierId !== null) {
            $atelier = $this->ateliers->forMember($atelierId, $actor);
            $this->ensureCanEdit($atelier, $actor);

            return ['user_id' => null, 'organization_id' => $atelier->id];
        }

        if (! $actor->isDesigner()) {
            throw new Error(self::NOT_DESIGNER);
        }

        return ['user_id' => $actor->id, 'organization_id' => null];
    }

    private function editable(User $actor, string $id): StageTemplate
    {
        /** @var StageTemplate|null $template */
        $template = StageTemplate::query()->find($id);
        if ($template === null) {
            throw new Error(self::NOT_FOUND);
        }

        if ($template->organization_id !== null) {
            try {
                $atelier = $this->ateliers->forMember($template->organization_id, $actor);
            } catch (Error) {
                throw new Error(self::NOT_FOUND);
            }
            $this->ensureCanEdit($atelier, $actor);
        } elseif ($template->user_id !== $actor->id) {
            throw new Error(self::NOT_FOUND);
        }

        return $template;
    }

    private function ensureCanEdit(Organization $atelier, User $actor): void
    {
        if (! $atelier->allows($actor, AtelierPermission::ManageTemplates)) {
            throw new Error(self::NO_PERMISSION);
        }
    }

    /**
     * @param  array{name: string, steps: list<array{name: string, mapsTo: string}>}  $input
     * @return array{0: string, 1: list<array{name: string, position: int, maps_to: string}>}
     */
    private function validated(array $input): array
    {
        $name = trim($input['name']);
        if ($name === '' || mb_strlen($name) > 60) {
            throw new Error(self::TEMPLATE_NAME);
        }

        $steps = $input['steps'];
        if (count($steps) < 5 || count($steps) > 20) {
            throw new Error(self::STEP_COUNT);
        }

        $rows = [];
        $last = -1;
        $seen = [];
        foreach (array_values($steps) as $i => $step) {
            $stepName = trim($step['name']);
            if ($stepName === '' || mb_strlen($stepName) > 40) {
                throw new Error(self::STEP_NAME);
            }

            $status = OrderStatus::tryFrom($step['mapsTo']);
            $rank = $status !== null ? array_search($status, self::PRODUCTION, true) : false;
            if ($rank === false || $rank < $last) {
                throw new Error(self::COVERAGE);
            }
            $last = $rank;
            $seen[$rank] = true;

            $rows[] = ['name' => $stepName, 'position' => $i + 1, 'maps_to' => $status->value];
        }

        if (count($seen) !== count(self::PRODUCTION)) {
            throw new Error(self::COVERAGE);
        }

        return [$name, $rows];
    }
}
