<?php

declare(strict_types=1);

namespace App\Filament\Resources\ReviewResource\Pages;

use App\Filament\Resources\ReviewResource;
use App\Models\Review;
use App\Services\Moderation\ModerationService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class ViewReview extends ViewRecord
{
    protected static string $resource = ReviewResource::class;

    protected function getHeaderActions(): array
    {
        /** @var Review $review */
        $review = $this->getRecord();

        return [
            Action::make('hide_review')
                ->label('Hide review')
                ->icon('heroicon-o-eye-slash')
                ->color('warning')
                ->visible(fn (): bool => $review->hidden_at === null
                    && Auth::user()?->can('hide', $review) === true)
                ->requiresConfirmation()
                ->modalDescription('Sets hidden_at + hide_reason; the review disappears from public listings until restored.')
                ->form([
                    Textarea::make('reason')
                        ->required()
                        ->minLength(5)
                        ->maxLength(500),
                ])
                ->action(function (array $data) use ($review): void {
                    try {
                        app(ModerationService::class)->hideReview($review, Auth::user(), $data['reason']);

                        FilamentNotification::make()
                            ->title('Review hidden')
                            ->success()
                            ->send();
                    } catch (Throwable $e) {
                        Log::error('Hide review failed', ['review_id' => $review->id, 'exception' => $e->getMessage()]);
                        FilamentNotification::make()
                            ->title('Could not hide review')
                            ->danger()
                            ->send();
                    }
                }),
        ];
    }
}
