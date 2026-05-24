<?php

declare(strict_types=1);

namespace App\Filament\Pages\System;

use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * AD-NIDLO-PAYOUT-11 - Landing page that collapses the 5 fee-config
 * surfaces into one nav entry. Each child page/resource sets
 * navigationParentItem = "Fee settings" so the sidebar shows just
 * one "Fee settings" item that expands to the children below it:
 *
 *   Service fees (defaults)         <- global Nidlo margin
 *   Service fees (country)          <- per-country surcharge
 *   Service fees (designer overrides)
 *   Platform commission (defaults)  <- global payout commission
 *   Commission overrides            <- per-designer commission
 *
 * Without this nesting the Money nav group had 9 entries (the 5
 * config items + Payments / Payouts / Refunds / Wallets) which
 * crowded the sidebar.
 */
class FeeSettingsPage extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationGroup = 'Money';

    protected static ?string $navigationLabel = 'Fee settings';

    protected static ?int $navigationSort = 19;

    protected static string $view = 'filament.pages.system.fee-settings';

    protected static ?string $slug = 'system/fee-settings';

    public static function canAccess(): bool
    {
        return Auth::user()?->can('payout.retry') === true;
    }
}
