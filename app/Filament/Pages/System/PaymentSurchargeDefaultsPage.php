<?php

declare(strict_types=1);

namespace App\Filament\Pages\System;

use App\Concerns\LogsAdminActions;
use App\Models\SystemSetting;
use App\Services\Payment\SurchargeDefaults;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * AD-NIDLO-PAYOUT-09 - Admin-managed global default for the Nidlo
 * service-fee surcharge. Stored in `system_settings` under the
 * `payment.surcharge.default` key. The cascade is:
 *
 *   per-designer override -> country row -> THIS DEFAULT -> 0
 *
 * Use the country resource to set per-country overrides; use this
 * page to set the fallback that applies when no country row exists.
 * An inactive country row short-circuits to a zero surcharge -
 * editing the global default does NOT re-enable a deliberately
 * disabled country.
 */
class PaymentSurchargeDefaultsPage extends Page implements HasForms
{
    use InteractsWithForms;
    use LogsAdminActions;

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationGroup = 'Money';

    protected static ?string $navigationParentItem = 'Fee settings';

    protected static ?string $navigationLabel = 'Service fees (defaults)';

    protected static ?int $navigationSort = 21;

    protected static string $view = 'filament.pages.system.payment-surcharge-defaults';

    protected static ?string $slug = 'system/payment-surcharge-defaults';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        return Auth::user()?->can('payout.retry') === true;
    }

    public function mount(): void
    {
        $defaults = SurchargeDefaults::load();
        $this->form->fill([
            'nidlo_margin_bps' => $defaults->nidloMarginBps,
            'nidlo_margin_cap_pesewas' => $defaults->nidloMarginCapPesewas,
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                TextInput::make('nidlo_margin_bps')
                    ->label('Default margin (bps)')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(5000)
                    ->required()
                    ->suffix('bps')
                    ->helperText('100 bps = 1%. Recommended baseline: 200 (2%). Covers the gateway withdrawal fee plus a small platform spread.'),
                TextInput::make('nidlo_margin_cap_pesewas')
                    ->label('Default margin cap (pesewas)')
                    ->numeric()
                    ->minValue(0)
                    ->required()
                    ->suffix('pesewas')
                    ->helperText('100 pesewas = GHS 1. Recommended baseline: 2000 (GHS 20). Caps the percentage at this flat amount for large payments.'),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $state = $this->form->getState();

        $newValue = [
            'nidlo_margin_bps' => (int) ($state['nidlo_margin_bps'] ?? SurchargeDefaults::FALLBACK_BPS),
            'nidlo_margin_cap_pesewas' => (int) ($state['nidlo_margin_cap_pesewas'] ?? SurchargeDefaults::FALLBACK_CAP_PESEWAS),
        ];

        $before = SurchargeDefaults::load();
        SystemSetting::put(SurchargeDefaults::SETTING_KEY, $newValue);
        $after = SurchargeDefaults::load();

        $changed = [];
        if ($before->nidloMarginBps !== $after->nidloMarginBps) {
            $changed['nidlo_margin_bps'] = ['from' => $before->nidloMarginBps, 'to' => $after->nidloMarginBps];
        }
        if ($before->nidloMarginCapPesewas !== $after->nidloMarginCapPesewas) {
            $changed['nidlo_margin_cap_pesewas'] = ['from' => $before->nidloMarginCapPesewas, 'to' => $after->nidloMarginCapPesewas];
        }

        if ($changed !== []) {
            $this->logAdminAction('payment_surcharge_default.updated', null, $changed);
        }

        Notification::make()
            ->title($changed === [] ? 'No changes' : 'Default surcharge saved')
            ->body($changed === [] ? null : 'New rates apply to the next payment in any country without a specific override.')
            ->success()
            ->send();
    }
}
