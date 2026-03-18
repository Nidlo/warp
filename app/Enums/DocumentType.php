<?php

declare(strict_types=1);

namespace App\Enums;

enum DocumentType: string
{
    case NationalId = 'national_id';
    case BusinessRegistration = 'business_registration';
    case Certificate = 'certificate';
    case PortfolioProof = 'portfolio_proof';
    case Other = 'other';
}
