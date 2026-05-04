<?php

declare(strict_types=1);

namespace App\Filament\Resources\VerificationDocumentResource\Pages;

use App\Filament\Resources\VerificationDocumentResource;
use Filament\Resources\Pages\ListRecords;

class ListVerificationDocuments extends ListRecords
{
    protected static string $resource = VerificationDocumentResource::class;
}
