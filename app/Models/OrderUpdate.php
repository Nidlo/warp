<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\OrderUpdateKind;
use App\Services\Order\StageTemplateService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * A status move on an order, or, with a kind, one of the team's check-ins
 * and their reviews, which the client never sees.
 *
 * @property OrderUpdateKind|null $kind
 * @property-read string $to_status_value
 */
class OrderUpdate extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'order_id',
        'from_status',
        'to_status',
        'notes',
        'photos',
        'updated_by',
        'proceeded_without_deposit',
        'step_id',
        'kind',
    ];

    protected function casts(): array
    {
        return [
            'from_status' => OrderStatus::class,
            'to_status' => OrderStatus::class,
            'photos' => 'array',
            'proceeded_without_deposit' => 'boolean',
            'kind' => OrderUpdateKind::class,
        ];
    }

    /**
     * What the signed-in viewer may see: status moves on any order, and
     * check-ins with their reviews only on orders they work on.
     *
     * @param  Builder<OrderUpdate>  $query
     * @return Builder<OrderUpdate>
     */
    public function scopeVisibleToViewer(Builder $query): Builder
    {
        $viewer = Auth::user();

        return $query->where(fn (Builder $q) => $q
            ->whereNull('kind')
            ->when($viewer instanceof User, fn (Builder $q) => $q->orWhereIn(
                'order_id',
                Order::query()->select('id')->workedOnBy($viewer),
            )));
    }

    protected function kindValue(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->kind?->value);
    }

    protected function fromStatusValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->from_status->value);
    }

    protected function toStatusValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->to_status->value);
    }

    /**
     * The stages a production start jumped over: status values on Nidlo's
     * stages, step ids on the order's own stages. Empty for any other update.
     *
     * @return list<string>
     */
    public function skipped(): array
    {
        if ($this->from_status !== OrderStatus::Confirmed) {
            return [];
        }

        if ($this->step_id !== null) {
            /** @var OrderStep|null $step */
            $step = $this->relationLoaded('step') ? $this->step : OrderStep::query()->find($this->step_id);
            if ($step === null) {
                return [];
            }

            return OrderStep::query()
                ->where('order_id', $this->order_id)
                ->where('position', '<', $step->position)
                ->orderBy('position')
                ->pluck('id')
                ->map(fn (mixed $id): string => (string) $id)
                ->values()
                ->all();
        }

        $reached = array_search($this->to_status, StageTemplateService::PRODUCTION, true);
        if ($reached === false) {
            return [];
        }

        return array_map(
            fn (OrderStatus $status): string => $status->value,
            array_slice(StageTemplateService::PRODUCTION, 0, (int) $reached),
        );
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<OrderStep, $this> */
    public function step(): BelongsTo
    {
        return $this->belongsTo(OrderStep::class, 'step_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
