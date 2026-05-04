<?php

declare(strict_types=1);

namespace App\Filament\Resources\WalletAccountResource\Pages;

use App\Filament\Resources\WalletAccountResource;
use Filament\Resources\Pages\ListRecords;

class ListWalletAccounts extends ListRecords
{
    protected static string $resource = WalletAccountResource::class;
}
