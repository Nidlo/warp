<?php

declare(strict_types=1);

namespace App\Enums;

/** The roles every new atelier starts with. */
enum DefaultAtelierRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Finance = 'finance';
    case Pa = 'pa';
    case Designer = 'designer';

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Owner',
            self::Admin => 'Admin',
            self::Finance => 'Finance',
            self::Pa => 'PA',
            self::Designer => 'Designer',
        };
    }

    /**
     * @return list<AtelierPermission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Owner, self::Admin => AtelierPermission::cases(),
            self::Finance => [
                AtelierPermission::ViewOrders,
                AtelierPermission::SeePrice,
                AtelierPermission::SeeCostBook,
                AtelierPermission::SeeInsights,
                AtelierPermission::ManageFinance,
            ],
            self::Pa => [
                AtelierPermission::ViewOrders,
                AtelierPermission::CreateOrders,
                AtelierPermission::AssignWork,
                AtelierPermission::SeeMaterials,
                AtelierPermission::SeeComments,
            ],
            self::Designer => [
                AtelierPermission::ViewOrders,
                AtelierPermission::SeeMaterials,
                AtelierPermission::SeeComments,
            ],
        };
    }
}
