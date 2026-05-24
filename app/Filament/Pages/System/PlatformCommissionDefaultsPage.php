<?php

declare(strict_types=1);

namespace App\Filament\Pages\System;

use App\Concerns\LogsAdminActions;
use App\Models\SystemSetting;
use App\Services\Payment\PlatformCommissionDefaults;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * AD-NIDLO-PAYOUT-10 - Admin-managed default platform commission
 * deducted from each designer payout. Cascade:
 *
 *   per-designer override (Fee overrides resource)
 *      ↓
 *   THIS DEFAULT (system_settings: platform.commission.default)
 *      ↓
 *   config/fees.php
 *
 * Set rate to 0 if you want designers to receive the full payment
 * (the Nidlo service-fee surcharge collected from the customer is
 * already covering gateway costs + platform spread). Setting the
 * rate to 0 also disables the minimum-fee floor so we don't
 * accidentally claw back 1 GHS from the "keeps everything" policy.
 */
class PlatformCommissionDefaultsPage extends Page implements HasForms
{
    use InteractsWithForms;
    use LogsAdminActions;

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'Money';

    protected static ?string $navigationParentItem = 'Fee settings';

    protected static ?string $navigationLabel = 'Platform commission (defaults)';

    protected static ?int $navigationSort = 20;

    protected static string $view = 'filament.pages.system.platform-commission-defaults';

    protected static ?string $slug = 'system/platform-commission-defaults';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        return Auth::user()?->can('payout.retry') === true;
    }

    public function mount(): void
    {
        $defaults = PlatformCommissionDefaults::load();
        $this->form->fill([
            'rate_percent' => $defaults->ratePercent,
            'minimum_pesewas' => $defaults->minimumPesewas,
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                TextInput::make('rate_percent')
                    ->label('Default commission rate (%)')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(100)
                    ->required()
                    ->suffix('%')
                    ->helperText('Whole percent (0-100). Set to 0 if the Nidlo service fee (collected from the customer) already covers our take and designers should receive in full.'),
                TextInput::make('minimum_pesewas')
                    ->label('Minimum commission floor (pesewas)')
                    ->numeric()
                    ->minValue(0)
                    ->required()
                    ->suffix('pesewas')
                    ->helperText('Floor applied when rate > 0. With rate=0 the floor is skipped entirely. 100 pesewas = GHS 1.'),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $state = $this->form->getState();

        $newValue = [
            'rate_percent' => (int) ($state['rate_percent'] ?? PlatformCommissionDefaults::FALLBACK_RATE_PERCENT),
            'minimum_pesewas' => (int) ($state['minimum_pesewas'] ?? PlatformCommissionDefaults::FALLBACK_MINIMUM_PESEWAS),
        ];

        $before = PlatformCommissionDefaults::load();
        SystemSetting::put(PlatformCommissionDefaults::SETTING_KEY, $newValue);
        $after = PlatformCommissionDefaults::load();

        $changed = [];
        if ($before->ratePercent !== $after->ratePercent) {
            $changed['rate_percent'] = ['from' => $before->ratePercent, 'to' => $after->ratePercent];
        }
        if ($before->minimumPesewas !== $after->minimumPesewas) {
            $changed['minimum_pesewas'] = ['from' => $before->minimumPesewas, 'to' => $after->minimumPesewas];
        }

        if ($changed !== []) {
            $this->logAdminAction('platform_commission_default.updated', null, $changed);
        }

        Notification::make()
            ->title($changed === [] ? 'No changes' : 'Platform commission saved')
            ->body($changed === [] ? null : 'New rates apply to the next payout for any designer without a specific override.')
            ->success()
            ->send();
    }
}
