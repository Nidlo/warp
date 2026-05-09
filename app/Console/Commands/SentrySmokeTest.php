<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Sentry\State\Scope;

use function Sentry\captureMessage;
use function Sentry\configureScope;

/**
 * One-shot Sentry smoke. Run after provisioning a Sentry project +
 * setting `SENTRY_DSN` to verify events actually land in the
 * dashboard before depending on Sentry for production observability.
 *
 *   php artisan sentry:smoke-test
 *
 * Exits 0 with a friendly skip message when the DSN is unset (so
 * `composer test` style runs in CI don't pollute Sentry). Exits 1
 * when the SDK isn't installed or the publish call fails.
 */
class SentrySmokeTest extends Command
{
    protected $signature = 'sentry:smoke-test
                            {--message= : Override the test message body}';

    protected $description = 'Fire a Sentry test event so an operator can verify the DSN is wired correctly';

    public function handle(): int
    {
        $dsn = (string) (config('sentry.dsn') ?? '');

        if ($dsn === '') {
            $this->warn('SENTRY_DSN is not set — skipping. Set it in .env to enable Sentry.');
            $this->line('Once set, re-run: php artisan sentry:smoke-test');

            return self::SUCCESS;
        }

        if (! function_exists('Sentry\\captureMessage')) {
            $this->error('sentry/sentry-laravel is not installed or not autoloaded.');

            return self::FAILURE;
        }

        $message = (string) ($this->option('message')
            ?: 'sentry:smoke-test — '.now()->toIso8601String());

        // Tag the event so it's trivially filterable in the Sentry UI.
        configureScope(function (Scope $scope): void {
            $scope->setTag('source', 'artisan');
            $scope->setTag('command', 'sentry:smoke-test');
            $scope->setTag('environment', (string) config('app.env'));
        });

        $eventId = captureMessage($message);

        if ($eventId === null) {
            $this->error('captureMessage returned null. Sentry SDK may not be initialised yet.');

            return self::FAILURE;
        }

        $this->info("Sentry test event sent. Event ID: {$eventId}");
        $this->line('Open https://sentry.io/issues/?query=is:unresolved and look for:');
        $this->line("  \"{$message}\"");
        $this->line('If it appears within ~30s, Sentry is wired correctly.');

        return self::SUCCESS;
    }
}
