<?php

declare(strict_types=1);

namespace App\Filament\Pages\System;

use App\Concerns\LogsAdminActions;
use App\Services\Messaging\MessagingRetentionSettings;
use App\Services\Notification\MailProviderSettings;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;

/**
 * Admin-managed email (Resend) credentials + outbound-message log
 * retention. The Resend API key + from-identity persist in
 * `system_settings` (DB override, .env fallback) so the key can be
 * rotated without a redeploy, mirroring the SMS gateways page. The
 * retention setting controls how many days of message logs the daily
 * `messaging:prune` command keeps.
 */
class MessagingSettingsPage extends Page implements HasForms
{
    use InteractsWithForms;
    use LogsAdminActions;

    protected static ?string $navigationIcon = 'heroicon-o-envelope';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?string $navigationLabel = 'Messaging settings';

    protected static ?int $navigationSort = 23;

    protected static string $view = 'filament.pages.system.messaging-settings';

    protected static ?string $slug = 'system/messaging-settings';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        return Auth::user()?->hasRole('super-admin') === true;
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'Email credentials and message log retention. Values saved here override the RESEND_API_KEY and MAIL_FROM_* env vars, which stay as the fallback.';
    }

    public function mount(): void
    {
        $mail = app(MailProviderSettings::class);
        $retention = app(MessagingRetentionSettings::class);

        $this->form->fill([
            'from_name' => $mail->fromName(),
            'from_address' => $mail->fromAddress(),
            'retention_days' => (string) $retention->days(),
        ]);
    }

    public function form(Form $form): Form
    {
        $mail = app(MailProviderSettings::class);
        $retention = app(MessagingRetentionSettings::class);

        return $form
            ->schema([
                Section::make('Email provider (Resend)')
                    ->icon('heroicon-o-envelope')
                    ->description('The sender name, address and API key for outgoing email.')
                    ->schema([
                        TextInput::make('from_name')
                            ->label('From name')
                            ->helperText($this->sourceHint($mail->source('mail.from_name')))
                            ->maxLength(100),
                        TextInput::make('from_address')
                            ->label('From address')
                            ->email()
                            ->helperText($this->sourceHint($mail->source('mail.from_address')))
                            ->maxLength(255),
                        TextInput::make('resend_api_key')
                            ->label('Resend API key')
                            ->helperText($this->secretHint($mail->source('mail.resend.api_key')))
                            ->password()
                            ->revealable()
                            ->autocomplete('off')
                            ->maxLength(255)
                            ->columnSpanFull(),
                    ])->columns(2),
                Section::make('Message log retention')
                    ->icon('heroicon-o-archive-box')
                    ->description('How long SMS and email logs are kept before the daily prune deletes them.')
                    ->schema([
                        Select::make('retention_days')
                            ->label('Keep message logs for')
                            ->options([
                                '1' => '1 day',
                                '2' => '2 days',
                                '7' => '7 days',
                                '14' => '14 days',
                                '30' => '30 days',
                                '90' => '90 days',
                            ])
                            ->required()
                            ->helperText($this->sourceHint($retention->source()).' Older SMS/email logs are deleted by the daily prune.'),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $mail = app(MailProviderSettings::class);
        $retention = app(MessagingRetentionSettings::class);
        $changed = [];

        $fromName = trim((string) ($state['from_name'] ?? ''));
        if ($fromName !== '' && $fromName !== $mail->fromName()) {
            $mail->setFromName($fromName);
            $changed[] = 'mail.from_name';
        }

        $fromAddress = trim((string) ($state['from_address'] ?? ''));
        if ($fromAddress !== '' && $fromAddress !== $mail->fromAddress()) {
            $mail->setFromAddress($fromAddress);
            $changed[] = 'mail.from_address';
        }

        $apiKey = trim((string) ($state['resend_api_key'] ?? ''));
        if ($apiKey !== '') {
            $mail->setApiKey($apiKey);
            $changed[] = 'mail.resend.api_key';
        }

        $days = (int) ($state['retention_days'] ?? 30);
        if ($days !== $retention->days()) {
            $retention->setDays($days);
            $changed[] = 'messaging.retention_days';
        }

        if ($changed !== []) {
            // Never log secret values - only which fields changed.
            $this->logAdminAction('system.messaging_settings_updated', null, ['changed' => $changed]);
        }

        Notification::make()
            ->title($changed === [] ? 'No changes' : 'Messaging settings saved')
            ->success()
            ->send();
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
