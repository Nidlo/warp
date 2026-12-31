<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ConversationKind;
use App\Enums\ExternalPaymentStatus;
use App\Enums\OrderOfferState;
use App\Enums\OrderStatus;
use App\Enums\PaymentScheduleStage;
use App\Enums\PaymentStatus;
use App\Enums\PaymentType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class Order extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    public const SELF_ORDER_MESSAGE = "You can't order from yourself.";

    protected $fillable = [
        'client_id',
        'designer_id',
        'organization_id',
        'measurement_id',
        'blueprint',
        'status',
        'budget_min',
        'budget_max',
        'decline_reason',
        'confirmed_price',
        'deadline',
        'is_rush',
        'notes',
        'delivered_at',
        'ready_at',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
        'client_phone',
        'client_name',
        'client_email',
        'is_internal',
        'deadline_start',
        'client_request_id',
        'current_step_id',
        'respond_by',
    ];

    protected function casts(): array
    {
        return [
            'blueprint' => 'array',
            'status' => OrderStatus::class,
            'budget_min' => 'integer',
            'budget_max' => 'integer',
            'confirmed_price' => 'integer',
            'deadline' => 'datetime',
            'deadline_start' => 'datetime',
            'delivered_at' => 'datetime',
            'ready_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'respond_by' => 'datetime',
            'is_rush' => 'boolean',
            'is_internal' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Order $order): void {
            if ($order->status === OrderStatus::Pending) {
                $order->respond_by ??= self::newResponseDeadline();
            }
        });
    }

    /** When a designer who is asked now has to answer by. */
    public static function newResponseDeadline(): Carbon
    {
        return now()->addHours(config('orders.response_window_hours'));
    }

    protected function statusValue(): Attribute
    {
        return Attribute::get(fn (): string => $this->status->value);
    }

    protected function clientDisplayName(): Attribute
    {
        return Attribute::get(function (): string {
            if ($this->client_id !== null && $this->relationLoaded('client') && $this->client !== null) {
                return $this->client->full_name ?? $this->client_name ?? 'Client';
            }

            return $this->client_name ?? 'Walk-in Client';
        });
    }

    /** When the designer has to answer by, while the order still waits for them. */
    protected function openRespondBy(): Attribute
    {
        return Attribute::get(fn (): ?Carbon => $this->respond_by !== null
            && $this->status === OrderStatus::Pending
            && self::query()->whereKey($this->id)->awaitingDesigner()->exists()
                ? $this->respond_by
                : null);
    }

    /** The order's atelier, unless it has closed since. */
    protected function openAtelierId(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->organization?->id);
    }

    protected function hasLinkedClient(): Attribute
    {
        return Attribute::get(fn (): bool => $this->client_id !== null);
    }

    /**
     * Whether the order has reached a terminal state (finished, delivered, or
     * dropped). Used to decide whether its lifecycle clock is still running.
     */
    public function isTerminal(): bool
    {
        return in_array($this->status, [
            OrderStatus::Ready,
            OrderStatus::Delivered,
            OrderStatus::Cancelled,
            OrderStatus::Declined,
        ], true);
    }

    /**
     * The short reference people see in messages, e.g. NID-3F9A2C1B. Taken
     * from the end of the id: ids are time-ordered, so their first characters
     * repeat across orders created within the same minute.
     */
    public function displayReference(): string
    {
        return 'NID-'.strtoupper(substr((string) $this->id, -8));
    }

    /**
     * Human label for how long the order has been in the system, from creation
     * to its terminal moment (or to now, suffixed "(open)", while it's still
     * live). Powers the admin order monitor's time-in-system column.
     */
    public function timeInSystemLabel(): string
    {
        $start = $this->created_at;
        if (! $start instanceof \Illuminate\Support\Carbon) {
            return '-';
        }

        $end = $this->ready_at
            ?? $this->delivered_at
            ?? $this->cancelled_at
            ?? ($this->isTerminal() ? $this->updated_at : now());

        $span = $start->diffForHumans($end, [
            'syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE,
            'parts' => 2,
        ]);

        return $this->isTerminal() ? $span : $span.' (open)';
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    /**
     * True when the designer already has an order with this user, so the
     * user is one of the designer's existing clients. A designer may only
     * link an account by id when this holds; new clients are matched by the
     * phone or email the designer actually knows.
     */
    public static function designerHasClient(string $designerId, string $clientId): bool
    {
        return self::query()
            ->where('designer_id', $designerId)
            ->where('client_id', $clientId)
            ->exists();
    }

    public function designer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'designer_id');
    }

    /**
     * The atelier that took this order; null for a designer's personal order.
     *
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Whose wallet this order's money is paid into: the atelier that took
     * it, even after the atelier closed, else the designer.
     */
    public function payee(): User|Organization|null
    {
        if ($this->organization_id !== null) {
            return Organization::withTrashed()->find($this->organization_id);
        }

        return $this->designer;
    }

    /**
     * New orders from a client that the designer hasn't answered. Any offer
     * from the designer is an answer; the client's own offers are not.
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeAwaitingDesigner(Builder $query): Builder
    {
        return $query
            ->where('status', OrderStatus::Pending->value)
            ->whereNotNull('client_id')
            ->whereDoesntHave('offers', fn (Builder $offers) => $offers->where(fn (Builder $q) => $q
                ->whereNull('order_offers.author_id')
                ->orWhereColumn('order_offers.author_id', '!=', 'orders.client_id')));
    }

    /**
     * Orders a designer took in their own name, never an atelier's.
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopePersonal(Builder $query): Builder
    {
        return $query->whereNull('organization_id');
    }

    /**
     * Orders the user works on: as their designer, as a member of their
     * atelier, or as someone ever assigned to them.
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeWorkedOnBy(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('designer_id', $user->id)
            ->orWhereIn('organization_id', OrganizationMember::query()->select('organization_id')->where('user_id', $user->id))
            ->orWhereIn('id', OrderAssignment::query()->select('order_id')->where('user_id', $user->id)));
    }

    /**
     * Orders whose team thread the user is in: the order's designer, a
     * current member of its atelier, or someone with an open assignment.
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeTeamOf(Builder $query, string $userId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where('designer_id', $userId)
            ->orWhereIn('organization_id', OrganizationMember::query()->select('organization_id')->where('user_id', $userId))
            ->orWhereIn('id', OrderAssignment::query()->open()->select('order_id')->where('user_id', $userId)));
    }

    /**
     * Everyone in the order's team thread right now.
     *
     * @return list<string>
     */
    public function teamMemberIds(): array
    {
        $members = $this->organization_id === null
            ? []
            : OrganizationMember::query()->where('organization_id', $this->organization_id)->pluck('user_id')->all();
        $assignees = OrderAssignment::query()->open()->where('order_id', $this->id)->pluck('user_id')->all();

        return array_values(array_unique(array_map('strval', [(string) $this->designer_id, ...$members, ...$assignees])));
    }

    public function measurement(): BelongsTo
    {
        return $this->belongsTo(Measurement::class);
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * Every price and deadline either side has offered, oldest first.
     *
     * @return HasMany<OrderOffer, $this>
     */
    public function offers(): HasMany
    {
        return $this->hasMany(OrderOffer::class)->orderBy('created_at');
    }

    /**
     * The offer waiting for an answer, if any.
     *
     * @return HasOne<OrderOffer, $this>
     */
    public function openOffer(): HasOne
    {
        return $this->hasOne(OrderOffer::class)->where('state', OrderOfferState::Open->value);
    }

    /** Close the open offer without an answer. */
    public function closeOpenOffer(): void
    {
        $this->openOffer()->first()?->update(['state' => OrderOfferState::Closed]);
    }

    /** The open offer's price. Load openOffer first when reading a list of orders. */
    protected function counterPrice(): Attribute
    {
        return Attribute::get(fn (): ?int => $this->openOffer?->amount);
    }

    protected function counterMessage(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->openOffer?->message);
    }

    protected function counterPriceAuthor(): Attribute
    {
        return Attribute::get(fn (): ?User => $this->openOffer?->author);
    }

    protected function counterPriceAt(): Attribute
    {
        return Attribute::get(fn (): ?Carbon => $this->openOffer?->created_at);
    }

    /** Per-order access an atelier owner set for members, over their role. */
    public function memberPermissions(): HasMany
    {
        return $this->hasMany(OrderMemberPermission::class);
    }

    /** @return HasMany<OrderStep, $this> */
    /** @return HasMany<OrderActivity, $this> */
    public function activities(): HasMany
    {
        return $this->hasMany(OrderActivity::class);
    }

    /** @return HasMany<OrderStep, $this> */
    public function steps(): HasMany
    {
        return $this->hasMany(OrderStep::class)->orderBy('position');
    }

    /**
     * The end of the deadline day. The date is stored as midnight where the
     * client is, so a day is counted from that moment, not in UTC.
     */
    public function deadlineEndsAt(): Carbon
    {
        return Carbon::parse($this->deadline)->addDay();
    }

    /** @return HasMany<OrderAssignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(OrderAssignment::class)->orderBy('created_at');
    }

    /** @return BelongsTo<OrderStep, $this> */
    public function currentStep(): BelongsTo
    {
        return $this->belongsTo(OrderStep::class, 'current_step_id');
    }

    public function updates(): HasMany
    {
        return $this->hasMany(OrderUpdate::class)->orderBy('created_at');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * Back-compat alias for the renamed items() relation. The Lighthouse
     * schema still exposes the old `materials` field marked @deprecated for
     * one release so older clients don't break.
     */
    public function materials(): HasMany
    {
        return $this->items();
    }

    public function garmentEases(): HasMany
    {
        return $this->hasMany(OrderGarmentEase::class);
    }

    public function conversation(): HasOne
    {
        return $this->hasOne(Conversation::class)->where('kind', ConversationKind::Client->value);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(Payout::class);
    }

    public function externalPayments(): HasMany
    {
        return $this->hasMany(ExternalPayment::class);
    }

    public function paymentScheduleItems(): HasMany
    {
        return $this->hasMany(PaymentScheduleItem::class)->orderBy('position');
    }

    public function paymentLinks(): HasMany
    {
        return $this->hasMany(PaymentLink::class)->latest();
    }

    public function disputes(): HasMany
    {
        return $this->hasMany(Dispute::class);
    }

    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }

    // ── Payment Computed Attributes ─────────────────────────────

    protected function paymentSummary(): Attribute
    {
        return Attribute::get(function (): ?array {
            if ($this->confirmed_price === null) {
                return null;
            }

            $confirmedPrice = (int) $this->confirmed_price;

            // Phase targets - derived from the designer's payment_schedule
            // when one exists; otherwise the legacy 50/50 split kicks in
            // for back-compat with orders created before the schedule
            // feature shipped (no data migration required).
            $scheduleItems = $this->relationLoaded('paymentScheduleItems')
                ? $this->paymentScheduleItems
                : $this->paymentScheduleItems()->get();

            if ($scheduleItems->isNotEmpty()) {
                $depositAmount = (int) $scheduleItems
                    ->filter(fn (PaymentScheduleItem $i) => $i->stage === PaymentScheduleStage::AtConfirmation)
                    ->sum(fn (PaymentScheduleItem $i) => $i->resolvePesewas($confirmedPrice));
                $balanceAmount = max(0, $confirmedPrice - $depositAmount);
            } else {
                $depositAmount = (int) ceil($confirmedPrice / 2);
                $balanceAmount = $confirmedPrice - $depositAmount;
            }

            // ── Gateway payments ────────────────────────────────────
            $payments = $this->relationLoaded('payments')
                ? $this->payments
                : $this->payments()->get();

            $depositPayments = $payments->filter(fn (Payment $p) => $p->type === PaymentType::Deposit);
            $balancePayments = $payments->filter(fn (Payment $p) => $p->type === PaymentType::Balance);

            $gatewayDepositPaid = (int) $depositPayments
                ->filter(fn (Payment $p) => $p->status === PaymentStatus::Success)
                ->sum('amount');
            $gatewayBalancePaid = (int) $balancePayments
                ->filter(fn (Payment $p) => $p->status === PaymentStatus::Success)
                ->sum('amount');
            $totalPaidGateway = $gatewayDepositPaid + $gatewayBalancePaid;

            // ── External (offline) payments ─────────────────────────
            $externalPayments = $this->relationLoaded('externalPayments')
                ? $this->externalPayments
                : $this->externalPayments()->get();

            $totalPaidExternal = (int) $externalPayments
                ->filter(fn (ExternalPayment $ep) => $ep->status === ExternalPaymentStatus::Confirmed)
                ->sum('amount');

            // External payments are untyped - apply to DEPOSIT first
            // (chronologically the first thing owed), overflow to balance.
            // Slice 4 reversed the prior balance-first ordering after the
            // user reported a deposit-sized offline payment leaving the
            // Pay-Deposit button visible: clients pay deposit-then-balance,
            // so externals should clear deposit first to match the
            // intuitive flow.
            $depositDeficit = max(0, $depositAmount - $gatewayDepositPaid);
            $externalAppliedToDeposit = min($totalPaidExternal, $depositDeficit);
            $externalAppliedToBalance = $totalPaidExternal - $externalAppliedToDeposit;

            // ── Amounts owed per phase ──────────────────────────────
            $depositOwed = max(0, $depositAmount - $gatewayDepositPaid - $externalAppliedToDeposit);
            $balanceOwed = max(0, $balanceAmount - $gatewayBalancePaid - $externalAppliedToBalance);

            $totalPaid = $totalPaidGateway + $totalPaidExternal;
            $amountRemaining = max(0, $confirmedPrice - $totalPaid);
            $isFullyPaid = $totalPaid >= $confirmedPrice;

            // ── Phase statuses ──────────────────────────────────────
            $staleThreshold = now()->subMinutes(10);

            if ($depositOwed <= 0) {
                $depositStatus = PaymentStatus::Success->value;
            } elseif ($depositPayments->contains(fn (Payment $p) => $p->status === PaymentStatus::Pending && $p->created_at->gt($staleThreshold))) {
                $depositStatus = PaymentStatus::Pending->value;
            } else {
                $depositStatus = null;
            }

            if ($balanceOwed <= 0) {
                $balanceStatus = PaymentStatus::Success->value;
            } elseif ($balancePayments->contains(fn (Payment $p) => $p->status === PaymentStatus::Pending && $p->created_at->gt($staleThreshold))) {
                $balanceStatus = PaymentStatus::Pending->value;
            } else {
                $balanceStatus = null;
            }

            // ── Per-installment progress (Slice 5) ─────────────────
            // Greedy allocation: walk the schedule in stage order and
            // fill each installment from total_paid until the pool runs
            // out. The result tells the FE which specific installments
            // are paid / partial / unpaid - clearer than the Deposit /
            // Balance binary on a multi-stage schedule. Legacy orders
            // without a schedule return an empty array (FE keeps the
            // old two-tile fallback).
            $installments = [];
            if ($scheduleItems->isNotEmpty()) {
                $pool = $totalPaid;
                $ordered = $scheduleItems
                    ->sortBy(fn (PaymentScheduleItem $i) => array_search($i->stage, PaymentScheduleStage::inOrder(), true))
                    ->values();

                /** @var PaymentScheduleItem $item */
                foreach ($ordered as $item) {
                    $due = $item->resolvePesewas($confirmedPrice);
                    $paid = min($pool, $due);
                    $pool -= $paid;

                    if ($paid >= $due && $due > 0) {
                        $status = 'paid';
                    } elseif ($paid > 0) {
                        $status = 'partial';
                    } else {
                        $status = 'unpaid';
                    }

                    /** @var PaymentScheduleStage $stage */
                    $stage = $item->stage;
                    $installments[] = [
                        'schedule_item_id' => $item->id,
                        'stage' => $stage->value,
                        'stage_label' => $stage->label(),
                        'amount_pesewas' => $due,
                        'paid_pesewas' => $paid,
                        'owed_pesewas' => max(0, $due - $paid),
                        'status' => $status,
                    ];
                }
            }

            return [
                'deposit_status' => $depositStatus,
                'balance_status' => $balanceStatus,
                'deposit_amount' => $depositAmount,
                'balance_amount' => $balanceAmount,
                'total_paid_gateway' => $totalPaidGateway,
                'total_paid_external' => $totalPaidExternal,
                'total_paid' => $totalPaid,
                'amount_remaining' => $amountRemaining,
                'deposit_owed' => $depositOwed,
                'balance_owed' => $balanceOwed,
                'is_fully_paid' => $isFullyPaid,
                'installments' => $installments,
            ];
        });
    }
}
