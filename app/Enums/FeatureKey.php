<?php

declare(strict_types=1);

namespace App\Enums;

enum FeatureKey: string
{
    case Ateliers = 'ateliers';
    case AccountSwitcher = 'account_switcher';
    case AtelierRoles = 'atelier_roles';
    case TeamProduction = 'team_production';
    case TeamThread = 'team_thread';
    case AtelierInsights = 'atelier_insights';
    case AtelierFinance = 'atelier_finance';

    public function label(): string
    {
        return match ($this) {
            self::Ateliers => 'Ateliers',
            self::AccountSwitcher => 'Account switcher',
            self::AtelierRoles => 'Atelier roles',
            self::TeamProduction => 'Team production',
            self::TeamThread => 'Team thread',
            self::AtelierInsights => 'Atelier insights',
            self::AtelierFinance => 'Atelier finance',
        };
    }
}
