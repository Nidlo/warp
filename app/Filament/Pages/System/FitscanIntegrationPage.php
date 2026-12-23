<?php

declare(strict_types=1);

namespace App\Filament\Pages\System;

use App\Concerns\LogsAdminActions;
use App\Services\Fitscan\FitscanIntegrationSettings;
use App\Services\Fitscan\FitscanService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Admin-managed Fitscan integration credentials.
 * Stores base URL + admin API key in `system_settings` so an admin
 * can rotate the key from the UI without redeploying or touching
 * `.env`. The .env values stay as a legacy fallback until a row
 * exists in `system_settings`.
 *
 * Cross-repo: the admin generates a key here, copies it to the
 * Fitscan host (via `python -m fitscan.cli set-admin-key <key>` or
 * pasting into `.env`), then restarts Fitscan. "Test Connection"
 * hits Fitscan's /api/v1/admin/celery/status to confirm the round-trip.
 */
class FitscanIntegrationPage extends Page implements HasForms
{
    use InteractsWithForms;
    use LogsAdminActions;

    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?string $navigationLabel = 'Fitscan integration';

    protected static ?int $navigationSort = 21;

    protected static string $view = 'filament.pages.system.fitscan-integration';

    protected static ?string $slug = 'system/fitscan-integration';

    /** @var array<string, mixed> */
    public array $data = [];

    public ?string $freshlyGeneratedKey = null;

    public static function canAccess(): bool
    {
        return Auth::user()?->hasRole('super-admin') === true;
    }

    public function mount(): void
    {
        $settings = app(FitscanIntegrationSettings::class);
        $this->form->fill([
            'base_url' => $settings->baseUrl(),
            'admin_api_key' => $settings->adminApiKey(),
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                TextInput::make('base_url')
                    ->label('Fitscan base URL')
                    ->placeholder('http://localhost:8008')
                    ->helperText(fn (): string => 'No trailing slash needed. Allowed hosts: '
                        .implode(', ', (array) config('services.fitscan.allowed_hosts', []))
                        .' (set with FITSCAN_ALLOWED_HOSTS).')
                    ->required()
                    ->maxLength(255),
                TextInput::make('admin_api_key')
                    ->label('Admin API key')
                    ->helperText('Shared secret on the X-Admin-API-Key header. Generated below; must also be set on the Fitscan host.')
                    ->password()
                    ->revealable()
                    ->autocomplete('off')
                    ->maxLength(255),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $settings = app(FitscanIntegrationSettings::class);

        $changed = [];
        $newUrl = (string) ($state['base_url'] ?? '');
        if ($newUrl !== '' && rtrim($newUrl, '/') !== $settings->baseUrl()) {
            try {
                $settings->setBaseUrl($newUrl);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['data.base_url' => $e->errors()['url'] ?? []]);
            }
            $changed[] = 'base_url';
        }

        $newKey = (string) ($state['admin_api_key'] ?? '');
        if ($newKey !== '' && $newKey !== $settings->adminApiKey()) {
            $settings->setAdminApiKey($newKey);
            $changed[] = 'admin_api_key';
        }

        if ($changed !== []) {
            // NEVER log the key itself - only which fields changed.
            $this->logAdminAction('system.fitscan_integration_updated', null, [
                'changed' => $changed,
            ]);
        }

        Notification::make()
            ->title($changed === [] ? 'No changes' : 'Fitscan settings saved')
            ->body($changed === [] ? null : 'Updated: '.implode(', ', $changed).'. Don\'t forget to mirror the key on the Fitscan host.')
            ->success()
            ->send();
    }

    public function generateNewKey(): void
    {
        $settings = app(FitscanIntegrationSettings::class);
        $key = $settings->regenerateAdminApiKey();
        $this->freshlyGeneratedKey = $key;
        $this->data['admin_api_key'] = $key;

        $this->logAdminAction('system.fitscan_integration_updated', null, [
            'changed' => ['admin_api_key'],
            'note' => 'regenerated',
        ]);

        Notification::make()
            ->title('New key generated')
            ->body('Copy it now - re-display requires reading from the input field below.')
            ->success()
            ->send();
    }

    public function testConnection(): void
    {
        $settings = app(FitscanIntegrationSettings::class);
        if (! $settings->isConfigured()) {
            Notification::make()
                ->title('Cannot test - URL and key required')
                ->danger()
                ->send();

            return;
        }

        try {
            $status = app(FitscanService::class)->celeryStatus();

            if ($status['reachable']) {
                Notification::make()
                    ->title('Fitscan reachable ✓')
                    ->body(sprintf(
                        '%d worker(s) connected. Broker reachable: %s.',
                        $status['workers_count'],
                        $status['broker_reachable'] ? 'yes' : 'no',
                    ))
                    ->success()
                    ->send();

                return;
            }

            Notification::make()
                ->title('Fitscan unreachable')
                ->body($status['error'] ?? 'No specific error returned.')
                ->danger()
                ->send();
        } catch (Throwable $e) {
            Log::error('Fitscan test connection failed', ['exception' => $e->getMessage()]);
            Notification::make()
                ->title('Couldn\'t reach Fitscan')
                ->body(app()->environment(['local', 'development', 'testing', 'staging'])
                    ? $e->getMessage()
                    : 'Check the URL and key, then try again.')
                ->danger()
                ->send();
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generate_new_key')
                ->label('Generate new key')
                ->icon('heroicon-o-key')
                ->color('warning')
                ->requiresConfirmation()
                ->modalDescription('Mints a fresh 64-character hex key and stores it. The current key (if any) is overwritten - running Fitscan instances with the old key stop authenticating until you propagate the new value to them.')
                ->action('generateNewKey'),
            Action::make('test_connection')
                ->label('Test connection')
                ->icon('heroicon-o-signal')
                ->color('gray')
                ->action('testConnection'),
        ];
    }
}
