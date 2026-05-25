<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentLinkStatus;
use App\Services\Payment\SurchargeService;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Designer-issued shareable payment link for an order.
 *
 * The link captures the amount at creation time so a later schedule
 * edit doesn't retroactively change what was asked of the client.
 * Tokens are URL-safe random strings (44 chars from 32 raw bytes
 * base64-encoded). The token is the only auth on the receiving page in
 * Slice 3; Slice 2 still requires a logged-in user to open it.
 */
class PaymentLink extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'order_id',
        'schedule_item_id',
        'label',
        'amount_pesewas',
        'token',
        'status',
        'used_at',
        'payment_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PaymentLinkStatus::class,
            'amount_pesewas' => 'integer',
            'used_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function scheduleItem(): BelongsTo
    {
        return $this->belongsTo(PaymentScheduleItem::class, 'schedule_item_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function isActive(): bool
    {
        return $this->status === PaymentLinkStatus::Active;
    }

    /**
     * Generate a URL-safe token. 32 random bytes -> 44-char string
     * after base64url with padding stripped. Sufficient entropy to make
     * online guessing the only attack vector (handled by throttling on
     * the receiving endpoint in Slice 3).
     */
    public static function generateToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    protected function statusValue(): Attribute
    {
        return Attribute::get(function (): string {
            /** @var PaymentLinkStatus $status */
            $status = $this->status;

            return $status->value;
        });
    }

    protected function statusLabel(): Attribute
    {
        return Attribute::get(function (): string {
            /** @var PaymentLinkStatus $status */
            $status = $this->status;

            return $status->label();
        });
    }

    /**
     * URL-safe slug useful in tests + the FE when composing the share
     * URL. Pure helper - the FE composes the actual URL itself.
     */
    public function publicPath(): string
    {
        return '/pay/'.Str::of($this->token)->trim();
    }

    /**
     * @var array{nidloMarginPesewas: int, totalChargedPesewas: int, marginRateBps: int, marginCapPesewas: int}|null
     */
    private ?array $surchargeBreakdownCache = null;

    /**
     * Compute the surcharge breakdown for this link on-the-fly. Cached
     * on the instance so multi-field reads (FE asks for both surcharge
     * + total in one query) only hit the resolver once per request.
     *
     * @return array{nidloMarginPesewas: int, totalChargedPesewas: int, marginRateBps: int, marginCapPesewas: int}
     */
    private function surchargeBreakdown(): array
    {
        if ($this->surchargeBreakdownCache !== null) {
            return $this->surchargeBreakdownCache;
        }

        $service = app(SurchargeService::class);

        /** @var Order|null $order */
        $order = $this->order;
        /** @var User|null $client */
        $client = $order?->client;
        $countryCode = $client?->country_code
            ?? (string) config('app.default_country_code', 'GH');

        $this->surchargeBreakdownCache = $service->calculate(
            linkAmountPesewas: (int) $this->amount_pesewas,
            countryCode: $countryCode,
            designerId: $order?->designer_id,
        );

        return $this->surchargeBreakdownCache;
    }

    protected function surchargeAmountPesewas(): Attribute
    {
        return Attribute::get(fn (): int => $this->surchargeBreakdown()['nidloMarginPesewas']);
    }

    protected function totalChargedPesewas(): Attribute
    {
        return Attribute::get(fn (): int => $this->surchargeBreakdown()['totalChargedPesewas']);
    }
}
