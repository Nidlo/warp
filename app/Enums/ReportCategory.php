<?php

declare(strict_types=1);

namespace App\Enums;

enum ReportCategory: string
{
    case Spam = 'spam';
    case Abuse = 'abuse';
    case Fraud = 'fraud';
    case Inappropriate = 'inappropriate';
    case Other = 'other';
}
