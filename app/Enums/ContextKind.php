<?php

declare(strict_types=1);

namespace App\Enums;

enum ContextKind: string
{
    case Client = 'client';
    case Designer = 'designer';
    case Atelier = 'organization';
}
