<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Production-stage gates at which a designer can require payment.
 *
 * Mirrors a subset of OrderStatus: pending / cancelled / declined /
 * paused are NOT payable stages (the order isn't progressing). We add
 * `at_confirmation` as a synthetic stage that means "before the order
 * leaves pending into confirmed" - the classic deposit slot. Everything
 * else is keyed to the moment the production status flips into that
 * state.
 */
enum PaymentScheduleStage: string
{
    case AtConfirmation = 'at_confirmation';
    case AtFabricReady = 'at_fabric_ready';
    case AtCutting = 'at_cutting';
    case AtSewing = 'at_sewing';
    case AtFinishing = 'at_finishing';
    case AtReady = 'at_ready';
    case AtDelivered = 'at_delivered';

    public function label(): string
    {
        return match ($this) {
            self::AtConfirmation => 'On confirmation',
            self::AtFabricReady => 'Once fabric is ready',
            self::AtCutting => 'When cutting starts',
            self::AtSewing => 'When sewing starts',
            self::AtFinishing => 'During finishing',
            self::AtReady => 'When the garment is ready',
            self::AtDelivered => 'On delivery',
        };
    }

    /**
     * Canonical display order - earliest stage first.
     *
     * @return list<self>
     */
    public static function inOrder(): array
    {
        return [
            self::AtConfirmation,
            self::AtFabricReady,
            self::AtCutting,
            self::AtSewing,
            self::AtFinishing,
            self::AtReady,
            self::AtDelivered,
        ];
    }
}
