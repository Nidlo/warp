<?php

declare(strict_types=1);

namespace App\Filament\Resources\CountryResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\CountryResource;
use App\Models\Country;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Wizard\Step;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;
use Throwable;

class EditCountry extends EditRecord
{
    use LogsAdminActions;

    protected static string $resource = CountryResource::class;

    protected function getHeaderActions(): array
    {
        /** @var Country $record */
        $record = $this->record;

        return [
            $this->activateCountryAction($record),
            DeleteAction::make()->after(function (): void {
                /** @var Country $deleted */
                $deleted = $this->record;
                $this->logAdminAction('country.deleted', $deleted, [
                    'iso2' => $deleted->iso2,
                    'name' => $deleted->name,
                ]);
            }),
        ];
    }

    /**
     * QA-AD-LOOKUP-002 - Multi-step prereq wizard. Activation requires
     * payment-gateway / SMS / legal sign-off, captured in metadata.prereq_checks.
     * The plain inline ToggleColumn flips work for ACTIVE→INACTIVE; this is
     * the canonical INACTIVE→ACTIVE path.
     */
    private function activateCountryAction(Country $record): Action
    {
        return Action::make('activate_country')
            ->label('Activate country')
            ->icon('heroicon-o-globe-alt')
            ->color('success')
            ->visible(fn (): bool => ! $record->is_active
                && Auth::user()?->hasRole('super-admin') === true)
            ->modalHeading("Activate {$record->name}")
            ->modalDescription('Walk through the prereq checklist. Each answer is stored in countries.metadata.prereq_checks for audit.')
            ->steps([
                Step::make('Payment gateway')
                    ->icon('heroicon-o-credit-card')
                    ->schema([
                        Radio::make('payment_gateway_answer')
                            ->label('Is Moolre or Paystack live in this country?')
                            ->options(['yes' => 'Yes', 'no' => 'No'])
                            ->required(),
                        Textarea::make('payment_gateway_notes')
                            ->label('Notes')
                            ->placeholder('e.g. Moolre confirmed live for MTN MoMo on 2026-04-30; Paystack supports card.')
                            ->maxLength(500),
                    ]),
                Step::make('SMS coverage')
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->schema([
                        Radio::make('sms_answer')
                            ->label('Does Arkesel or Hubtel deliver to this country?')
                            ->options(['yes' => 'Yes', 'no' => 'No'])
                            ->required(),
                        Textarea::make('sms_notes')
                            ->label('Notes')
                            ->placeholder('e.g. Arkesel confirmed delivery; Hubtel pending.')
                            ->maxLength(500),
                    ]),
                Step::make('Legal compliance')
                    ->icon('heroicon-o-shield-check')
                    ->schema([
                        Checkbox::make('legal_confirmed')
                            ->label('I have confirmed legal review for this country.')
                            ->required()
                            ->accepted(),
                        Textarea::make('legal_notes')
                            ->label('Jurisdiction notes')
                            ->placeholder('Compliance officer + date, ToS jurisdiction clause, payment regulator status.')
                            ->required()
                            ->minLength(10)
                            ->maxLength(1000),
                    ]),
                Step::make('Confirm')
                    ->icon('heroicon-o-check-circle')
                    ->schema([
                        Placeholder::make('summary')
                            ->label('Summary')
                            ->content(fn (): HtmlString => new HtmlString(
                                'Submitting will set <code>is_active = true</code> and write the responses above to <code>countries.metadata.prereq_checks</code>. Audit-logged with action <code>country.activated_via_wizard</code>.',
                            )),
                    ]),
            ])
            ->action(function (array $data) use ($record): void {
                try {
                    $payload = [
                        'payment_gateway' => [
                            'answer' => $data['payment_gateway_answer'] ?? null,
                            'notes' => $data['payment_gateway_notes'] ?? null,
                        ],
                        'sms' => [
                            'answer' => $data['sms_answer'] ?? null,
                            'notes' => $data['sms_notes'] ?? null,
                        ],
                        'legal' => [
                            'confirmed' => (bool) ($data['legal_confirmed'] ?? false),
                            'notes' => $data['legal_notes'] ?? null,
                        ],
                        'activated_at' => now()->toIso8601String(),
                        'activated_by' => Auth::id(),
                    ];

                    DB::transaction(function () use ($record, $payload): void {
                        $existingMetadata = is_array($record->metadata) ? $record->metadata : [];

                        $record->update([
                            'is_active' => true,
                            'metadata' => array_merge($existingMetadata, ['prereq_checks' => $payload]),
                        ]);
                    });

                    $this->logAdminAction('country.activated_via_wizard', $record, [
                        'iso2' => $record->iso2,
                        'name' => $record->name,
                        'prereq_checks' => $payload,
                    ]);

                    FilamentNotification::make()
                        ->title("{$record->name} activated")
                        ->body('Prereq checklist recorded in metadata. Phone-validation cache flush is a separate action - run it when the change should take effect.')
                        ->success()
                        ->send();
                } catch (Throwable $e) {
                    Log::error('Activate country wizard failed', [
                        'country_id' => $record->id,
                        'exception' => $e->getMessage(),
                    ]);

                    FilamentNotification::make()
                        ->title('Could not activate country')
                        ->body('No changes saved (transaction rolled back).')
                        ->danger()
                        ->send();
                }
            });
    }

    protected function afterSave(): void
    {
        /** @var Country $record */
        $record = $this->record;
        $changes = $record->getChanges();

        $this->logAdminAction('country.updated', $record, [
            'iso2' => $record->iso2,
            'changed' => array_keys($changes),
        ]);
    }
}
