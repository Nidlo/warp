<?php

declare(strict_types=1);

namespace App\Filament\Pages\System;

use App\Concerns\LogsAdminActions;
use App\Models\SystemSetting;
use App\Services\Sms\SmsGatewayResolver;
use App\Services\Sms\SmsService;
use Filament\Forms\Components\Radio;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * Admin-managed SMS gateway selection. Lets a super-admin swap which of
 * the three providers (Arkesel, Hubtel, Moolre) is primary vs failover
 * at runtime. The choice persists in `system_settings` (keys
 * `sms.primary` / `sms.failover`) and SmsServiceProvider re-reads on
 * the next container resolve so the change takes effect for every
 * outgoing OTP / notification / order alert.
 *
 * Defaults if nothing is set: Arkesel primary, Hubtel failover.
 * "None" on failover wires in a NullSmsGateway that silently no-ops,
 * which is what you want when only one provider has credit and you
 * don't want the second attempt either.
 */
class SmsSettingsPage extends Page implements HasForms
{
    use InteractsWithForms;
    use LogsAdminActions;

    protected static ?string $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?string $navigationLabel = 'SMS gateways';

    protected static ?int $navigationSort = 22;

    protected static string $view = 'filament.pages.system.sms-settings';

    protected static ?string $slug = 'system/sms-settings';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        return Auth::user()?->hasRole('super-admin') === true;
    }

    public function mount(): void
    {
        $this->form->fill([
            'primary' => (string) SystemSetting::get('sms.primary', 'arkesel'),
            'failover' => (string) SystemSetting::get('sms.failover', 'hubtel'),
        ]);
    }

    public function form(Form $form): Form
    {
        $providerOptions = [
            'arkesel' => 'Arkesel',
            'hubtel' => 'Hubtel',
            'moolre' => 'Moolre',
        ];

        return $form
            ->schema([
                Radio::make('primary')
                    ->label('Primary gateway')
                    ->helperText('Every outgoing SMS is tried here first. If it returns failure (no credit, rate-limit, network blip), the failover below is tried next.')
                    ->options($providerOptions)
                    ->required()
                    ->inline(),
                Radio::make('failover')
                    ->label('Failover gateway')
                    ->helperText('Tried only when the primary fails. Pick "None" if you only want the primary attempted (silent drop on failure).')
                    ->options($providerOptions + ['none' => 'None (no failover)'])
                    ->required()
                    ->inline(),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $newPrimary = (string) ($state['primary'] ?? 'arkesel');
        $newFailover = (string) ($state['failover'] ?? 'hubtel');

        if (! in_array($newPrimary, SmsGatewayResolver::SUPPORTED, true)
            || $newPrimary === 'none') {
            Notification::make()->title('Invalid primary gateway')->danger()->send();

            return;
        }
        if (! in_array($newFailover, SmsGatewayResolver::SUPPORTED, true)) {
            Notification::make()->title('Invalid failover gateway')->danger()->send();

            return;
        }

        $previousPrimary = (string) SystemSetting::get('sms.primary', 'arkesel');
        $previousFailover = (string) SystemSetting::get('sms.failover', 'hubtel');

        $changed = [];
        if ($newPrimary !== $previousPrimary) {
            SystemSetting::put('sms.primary', $newPrimary);
            $changed['primary'] = ['from' => $previousPrimary, 'to' => $newPrimary];
        }
        if ($newFailover !== $previousFailover) {
            SystemSetting::put('sms.failover', $newFailover);
            $changed['failover'] = ['from' => $previousFailover, 'to' => $newFailover];
        }

        if ($changed !== []) {
            $this->logAdminAction('system.sms_gateways_updated', null, [
                'changed' => $changed,
            ]);

            // Drop the cached SmsService so the next caller picks the new
            // pairing up immediately instead of after the worker recycles.
            app()->forgetInstance(SmsService::class);
        }

        Notification::make()
            ->title($changed === [] ? 'No changes' : 'SMS gateways saved')
            ->success()
            ->send();
    }
}
