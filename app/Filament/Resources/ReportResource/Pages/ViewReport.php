<?php

declare(strict_types=1);

namespace App\Filament\Resources\ReportResource\Pages;

use App\Filament\Resources\ReportResource;
use App\Models\Message;
use App\Models\Report;
use App\Models\Review;
use App\Services\Moderation\ModerationService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class ViewReport extends ViewRecord
{
    protected static string $resource = ReportResource::class;

    protected function getHeaderActions(): array
    {
        /** @var Report $report */
        $report = $this->getRecord();

        return [
            $this->hideTargetAction($report),
            $this->resolveAction($report),
            $this->dismissAction($report),
        ];
    }

    private function hideTargetAction(Report $report): Action
    {
        return Action::make('hide_target')
            ->label('Hide target')
            ->icon('heroicon-o-eye-slash')
            ->color('warning')
            ->visible(fn (): bool => $report->isOpen()
                && Auth::user()?->can('hideTarget', $report) === true
                && in_array($report->target_type, [Message::class, Review::class], true))
            ->requiresConfirmation()
            ->modalDescription('Soft-hides the underlying message or review and audit-logs the action. Does not auto-resolve the report.')
            ->form([
                Textarea::make('reason')
                    ->required()
                    ->minLength(5)
                    ->maxLength(500),
            ])
            ->action(function (array $data) use ($report): void {
                try {
                    $service = app(ModerationService::class);
                    $target = $report->target;

                    if ($target instanceof Message) {
                        $service->hideMessage($target, Auth::user(), $data['reason']);
                    } elseif ($target instanceof Review) {
                        $service->hideReview($target, Auth::user(), $data['reason']);
                    } else {
                        FilamentNotification::make()
                            ->title('Cannot hide this target type from here')
                            ->danger()
                            ->send();

                        return;
                    }

                    FilamentNotification::make()
                        ->title('Target hidden')
                        ->success()
                        ->send();
                } catch (Throwable $e) {
                    Log::error('Hide target failed', ['report_id' => $report->id, 'exception' => $e->getMessage()]);
                    FilamentNotification::make()
                        ->title('Could not hide target')
                        ->danger()
                        ->send();
                }
            });
    }

    private function resolveAction(Report $report): Action
    {
        return Action::make('resolve')
            ->label('Resolve')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->visible(fn (): bool => $report->isOpen()
                && Auth::user()?->can('resolve', $report) === true)
            ->requiresConfirmation()
            ->form([
                Textarea::make('notes')
                    ->label('Resolution notes')
                    ->required()
                    ->minLength(5)
                    ->maxLength(2000),
            ])
            ->action(function (array $data) use ($report): void {
                try {
                    app(ModerationService::class)->resolveReport($report, Auth::user(), $data['notes']);

                    FilamentNotification::make()
                        ->title('Report resolved')
                        ->success()
                        ->send();
                } catch (Throwable $e) {
                    Log::error('Resolve report failed', ['report_id' => $report->id, 'exception' => $e->getMessage()]);
                    FilamentNotification::make()
                        ->title('Could not resolve report')
                        ->danger()
                        ->send();
                }
            });
    }

    private function dismissAction(Report $report): Action
    {
        return Action::make('dismiss')
            ->label('Dismiss')
            ->icon('heroicon-o-no-symbol')
            ->color('gray')
            ->visible(fn (): bool => $report->isOpen()
                && Auth::user()?->can('dismiss', $report) === true)
            ->requiresConfirmation()
            ->form([
                Textarea::make('reason')
                    ->label('Dismiss reason')
                    ->required()
                    ->minLength(5)
                    ->maxLength(500),
            ])
            ->action(function (array $data) use ($report): void {
                try {
                    app(ModerationService::class)->dismissReport($report, Auth::user(), $data['reason']);

                    FilamentNotification::make()
                        ->title('Report dismissed')
                        ->success()
                        ->send();
                } catch (Throwable $e) {
                    Log::error('Dismiss report failed', ['report_id' => $report->id, 'exception' => $e->getMessage()]);
                    FilamentNotification::make()
                        ->title('Could not dismiss report')
                        ->danger()
                        ->send();
                }
            });
    }
}
