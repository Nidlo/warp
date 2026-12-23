<?php

declare(strict_types=1);

namespace App\Filament\Pages\System;

use App\Concerns\LogsAdminActions;
use App\Models\SystemSetting;
use App\Services\Sms\SmsGatewayResolver;
use App\Services\Sms\SmsProviderSettings;
use App\Services\Sms\SmsService;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;

/**
 * Admin-managed SMS gateway selection + per-provider credentials. Lets a
 * super-admin swap which provider (Arkesel, Hubtel, Moolre) is primary vs
 * failover, AND rotate each provider's sender ID + API credentials at
 * runtime - both persist in `system_settings` and SmsServiceProvider
 * re-reads on the next container resolve, so a throttled sender ID or a
 * credit-exhausted key is fixed without touching `.env` or redeploying.
 *
 * Sender IDs are prefilled with the value currently in effect (DB override
 * or .env). Secret fields are left blank: enter a value to rotate, leave
 * blank to keep the current one. The helper text shows whether each value
 * comes from the database or .env.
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

    public function getSubheading(): string|Htmlable|null
    {
        return "Pick which provider sends Nidlo's OTPs, order alerts and notifications. The primary is tried first; if it returns a failure the failover fires automatically. Stored in system settings so a switch takes effect for the next outgoing SMS without a redeploy.";
    }

    public function mount(): void
    {
        $settings = app(SmsProviderSettings::class);

        $this->form->fill([
            'primary' => (string) SystemSetting::get('sms.primary', 'arkesel'),
            'failover' => (string) SystemSetting::get('sms.failover', 'hubtel'),
            'arkesel_sender_id' => $settings->arkeselSenderId(),
            'hubtel_sender_id' => $settings->hubtelSenderId(),
            'hubtel_client_id' => $settings->hubtelClientId(),
            'moolre_sender_id' => $settings->moolreSenderId(),
        ]);
    }

    public function form(Form $form): Form
    {
        $settings = app(SmsProviderSettings::class);
        $providerOptions = [
            'arkesel' => 'Arkesel',
            'hubtel' => 'Hubtel',
            'moolre' => 'Moolre',
        ];

        return $form
            ->schema([
                Section::make('Routing')
                    ->icon('heroicon-o-arrows-right-left')
                    ->schema([
                        Radio::make('primary')
                            ->label('Primary gateway')
                            ->helperText('Every outgoing SMS is tried here first. If it fails (no credit, rate-limit, network blip), the failover below is tried next.')
                            ->options($providerOptions)
                            ->required()
                            ->inline(),
                        Radio::make('failover')
                            ->label('Failover gateway')
                            ->helperText('Tried only when the primary fails. Pick "None" if you only want the primary attempted.')
                            ->options($providerOptions + ['none' => 'None (no failover)'])
                            ->required()
                            ->inline(),
                    ]),
                Section::make('Arkesel credentials')
                    ->icon('heroicon-o-key')
                    ->schema([
                        TextInput::make('arkesel_sender_id')
                            ->label('Sender ID')
                            ->helperText($this->sourceHint($settings->source('sms.arkesel.sender_id')))
                            ->maxLength(11),
                        TextInput::make('arkesel_api_key')
                            ->label('API key')
                            ->helperText($this->secretHint($settings->source('sms.arkesel.api_key')))
                            ->password()
                            ->revealable()
                            ->autocomplete('off')
                            ->maxLength(255),
                    ])->columns(2),
                Section::make('Hubtel credentials')
                    ->icon('heroicon-o-key')
                    ->schema([
                        TextInput::make('hubtel_sender_id')
                            ->label('Sender ID')
                            ->helperText($this->sourceHint($settings->source('sms.hubtel.sender_id')))
                            ->maxLength(11),
                        TextInput::make('hubtel_client_id')
                            ->label('Client ID')
                            ->helperText($this->sourceHint($settings->source('sms.hubtel.client_id')))
                            ->maxLength(255),
                        TextInput::make('hubtel_client_secret')
                            ->label('Client secret')
                            ->helperText($this->secretHint($settings->source('sms.hubtel.client_secret')))
                            ->password()
                            ->revealable()
                            ->autocomplete('off')
                            ->maxLength(255),
                    ])->columns(2),
                Section::make('Moolre credentials')
                    ->icon('heroicon-o-key')
                    ->schema([
                        TextInput::make('moolre_sender_id')
                            ->label('Sender ID')
                            ->helperText($this->sourceHint($settings->source('sms.moolre.sender_id')))
                            ->maxLength(11),
                        TextInput::make('moolre_vaskey')
                            ->label('VAS key')
                            ->helperText($this->secretHint($settings->source('sms.moolre.vaskey')))
                            ->password()
                            ->revealable()
                            ->autocomplete('off')
                            ->maxLength(255),
                    ])->columns(2),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $state = $this->form->getState();

        $this->saveRouting($state);
        $this->saveCredentials($state);

        Notification::make()->title('SMS settings saved')->success()->send();
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function saveRouting(array $state): void
    {
        $newPrimary = (string) ($state['primary'] ?? 'arkesel');
        $newFailover = (string) ($state['failover'] ?? 'hubtel');

        if (! in_array($newPrimary, SmsGatewayResolver::SUPPORTED, true) || $newPrimary === 'none') {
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
            $this->logAdminAction('system.sms_gateways_updated', null, ['changed' => $changed]);
            app()->forgetInstance(SmsService::class);
        }
    }

    /**
     * Persist sender IDs (write when changed) and secrets (write only when a
     * value is entered). The audit entry records which fields changed, never
     * the secret values themselves.
     *
     * @param  array<string, mixed>  $state
     */
    private function saveCredentials(array $state): void
    {
        $settings = app(SmsProviderSettings::class);
        $changed = [];

        $senderIds = [
            'sms.arkesel.sender_id' => [$state['arkesel_sender_id'] ?? '', $settings->arkeselSenderId()],
            'sms.hubtel.sender_id' => [$state['hubtel_sender_id'] ?? '', $settings->hubtelSenderId()],
            'sms.moolre.sender_id' => [$state['moolre_sender_id'] ?? '', $settings->moolreSenderId()],
            'sms.hubtel.client_id' => [$state['hubtel_client_id'] ?? '', $settings->hubtelClientId()],
        ];
        foreach ($senderIds as $key => [$new, $current]) {
            $new = trim((string) $new);
            if ($new !== '' && $new !== $current) {
                $settings->setPlain($key, $new);
                $changed[] = $key;
            }
        }

        $secrets = [
            'sms.arkesel.api_key' => $state['arkesel_api_key'] ?? '',
            'sms.hubtel.client_secret' => $state['hubtel_client_secret'] ?? '',
            'sms.moolre.vaskey' => $state['moolre_vaskey'] ?? '',
        ];
        foreach ($secrets as $key => $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                $settings->setSecret($key, $value);
                $changed[] = $key;
            }
        }

        if ($changed !== []) {
            $this->logAdminAction('system.sms_credentials_updated', null, ['changed' => $changed]);
            app()->forgetInstance(SmsService::class);
        }
    }

    private function sourceHint(string $source): string
    {
        return $source === 'database'
            ? 'Currently using the value saved here (overrides .env).'
            : 'Currently using the .env default. Set a value here to override it.';
    }

    private function secretHint(string $source): string
    {
        return ($source === 'database'
            ? 'A key is saved here (overrides .env).'
            : 'Using the .env key.')
            .' Enter a value to rotate it; leave blank to keep the current one.';
    }
}
