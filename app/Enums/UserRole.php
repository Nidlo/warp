<?php

declare(strict_types=1);

namespace App\Enums;

enum UserRole: string
{
    case Client = 'client';
    case Designer = 'designer';
    case Organization = 'organization';
}
