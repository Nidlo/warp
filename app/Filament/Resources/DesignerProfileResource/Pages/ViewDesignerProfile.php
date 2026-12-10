<?php

declare(strict_types=1);

namespace App\Filament\Resources\DesignerProfileResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Enums\OrderStatus;
use App\Filament\Resources\DesignerProfileResource;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Services\Order\OrderService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ViewDesignerProfile extends ViewRecord
{
    use LogsAdminActions;

    protected static string $resource = DesignerProfileResource::class;

    protected function getHeaderActions(): array
    {
        /** @var DesignerProfile $profile */
        $profile = $this->getRecord();

        return [
            EditAction::make(),
            $this->toggleAcceptingAction($profile),
            $this->editSpecializationsAction($profile),
            $this->hideImageAction($profile),
            $this->forceDeleteImageAction($profile),
            $this->restoreAction($profile),
            $this->hardDeleteAction($profile),
        ];
    }

    private function toggleAcceptingAction(DesignerProfile $profile): Action
    {
        $isAccepting = (bool) $profile->is_accepting_orders;

        return Action::make('toggle_accepting')
            ->label($isAccepting ? 'Pause accepting orders' : 'Resume accepting orders')
            ->icon($isAccepting ? 'heroicon-o-pause-circle' : 'heroicon-o-play-circle')
            ->color($isAccepting ? 'warning' : 'success')
            ->visible(fn (): bool => ! $profile->trashed()
                && Auth::user()?->can('toggleAccepting', $profile) === true)
            ->requiresConfirmation()
            ->modalHeading($isAccepting ? 'Pause designer (admin override)' : 'Resume designer')
            ->modalDescription('The designer can still flip this themselves from the PWA - admin override is for ops use cases (suspended pending review, etc.).')
            ->action(function () use ($profile, $isAccepting): void {
                $this->doToggleAccepting($profile, ! $isAccepting);
            });
    }

    private function editSpecializationsAction(DesignerProfile $profile): Action
    {
        return Action::make('edit_specializations')
            ->label('Edit specializations')
            ->icon('heroicon-o-tag')
            ->color('info')
            ->visible(fn (): bool => ! $profile->trashed()
                && Auth::user()?->can('update', $profile) === true)
            ->form([
                TagsInput::make('specializations')
                    ->placeholder('Type and press Enter')
                    ->default(fn () => is_array($profile->specializations) ? $profile->specializations : []),
            ])
            ->action(function (array $data) use ($profile): void {
                $this->doEditSpecializations($profile, (array) ($data['specializations'] ?? []));
            });
    }

    private function hideImageAction(DesignerProfile $profile): Action
    {
        return Action::make('hide_portfolio_image')
            ->label('Hide a portfolio image')
            ->icon('heroicon-o-eye-slash')
            ->color('warning')
            ->visible(fn (): bool => ! $profile->trashed()
                && is_array($profile->portfolio_images)
                && count($profile->portfolio_images) > 0
                && Auth::user()?->can('moderatePortfolio', $profile) === true)
            ->form([
                Select::make('image_index')
                    ->label('Which image')
                    ->options(self::portfolioOptions($profile))
                    ->required(),
            ])
            ->action(function (array $data) use ($profile): void {
                $this->doHideImage($profile, (int) $data['image_index']);
            });
    }

    private function forceDeleteImageAction(DesignerProfile $profile): Action
    {
        return Action::make('force_delete_portfolio_image')
            ->label('Force-delete a portfolio image')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(fn (): bool => ! $profile->trashed()
                && is_array($profile->portfolio_images)
                && count($profile->portfolio_images) > 0
                && Auth::user()?->can('forceDeletePortfolioImage', $profile) === true)
            ->requiresConfirmation()
            ->modalHeading('Force-delete a portfolio image')
            ->modalDescription('Removes the image from the designer\'s portfolio array. The ImageKit asset is purged by the weekly orphan-cleanup cron (failure-modes §11.6). Super-admin only.')
            ->form([
                Select::make('image_index')
                    ->label('Which image')
                    ->options(self::portfolioOptions($profile))
                    ->required(),
            ])
            ->action(function (array $data) use ($profile): void {
                $this->doForceDeleteImage($profile, (int) $data['image_index']);
            });
    }

    private function hardDeleteAction(DesignerProfile $profile): Action
    {
        return Action::make('hard_delete')
            ->label('Hard-delete designer profile')
            ->icon('heroicon-o-no-symbol')
            ->color('danger')
            ->visible(fn (): bool => ! $profile->trashed()
                && Auth::user()?->can('hardDelete', $profile) === true)
            ->requiresConfirmation()
            ->modalHeading('Hard-delete designer profile')
            ->modalDescription('Cancels every active order (with refund per OrderService) and soft-deletes the DesignerProfile. The user account is preserved - they keep client capability per the platform\'s capability model. Super-admin only.')
            ->form([
                Textarea::make('reason')
                    ->label('Reason')
                    ->placeholder('e.g. designer absent for 90+ days, repeated cancellations.')
                    ->required()
                    ->minLength(10)
                    ->maxLength(500),
            ])
            ->action(function (array $data) use ($profile): void {
                $this->doHardDelete($profile, $data['reason']);
            });
    }

    private function restoreAction(DesignerProfile $profile): Action
    {
        return Action::make('restore')
            ->label('Restore designer profile')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('success')
            ->visible(fn (): bool => $profile->trashed()
                && Auth::user()?->can('restore', $profile) === true)
            ->requiresConfirmation()
            ->modalHeading('Undo hard-delete')
            ->modalDescription('Brings the designer profile back. Cancelled orders STAY cancelled - those refunds already fired. Use only if the hard-delete itself was a mistake.')
            ->action(function () use ($profile): void {
                $this->doRestore($profile);
            });
    }

    // ── Action handlers ───────────────────────────────────────────────

    private function doToggleAccepting(DesignerProfile $profile, bool $newState): void
    {
        try {
            $profile->update(['is_accepting_orders' => $newState]);

            $this->logAdminAction('designer.accepting_toggled', $profile, [
                'new_state' => $newState,
            ]);

            FilamentNotification::make()
                ->title($newState ? 'Designer is now accepting orders' : 'Designer paused')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Toggle accepting failed', [
                'profile_id' => $profile->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not toggle accepting state')
                ->danger()
                ->send();
        }
    }

    /**
     * @param  list<string>  $newSpecializations
     */
    private function doEditSpecializations(DesignerProfile $profile, array $newSpecializations): void
    {
        try {
            $previous = is_array($profile->specializations) ? $profile->specializations : [];
            $profile->update(['specializations' => $newSpecializations]);

            $this->logAdminAction('designer.specializations_updated', $profile, [
                'previous' => $previous,
                'new' => $newSpecializations,
                'added' => array_values(array_diff($newSpecializations, $previous)),
                'removed' => array_values(array_diff($previous, $newSpecializations)),
            ]);

            FilamentNotification::make()
                ->title('Specializations updated')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Update specializations failed', [
                'profile_id' => $profile->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not update specializations')
                ->danger()
                ->send();
        }
    }

    private function doHideImage(DesignerProfile $profile, int $index): void
    {
        $images = is_array($profile->portfolio_images) ? $profile->portfolio_images : [];

        if (! array_key_exists($index, $images)) {
            FilamentNotification::make()
                ->title('Image index out of range')
                ->danger()
                ->send();

            return;
        }

        try {
            $images[$index]['is_hidden'] = true;
            $profile->update(['portfolio_images' => $images]);

            $this->logAdminAction('designer.portfolio_image_hidden', $profile, [
                'image_index' => $index,
                'image_url' => $images[$index]['url'] ?? null,
            ]);

            FilamentNotification::make()
                ->title('Image hidden')
                ->body('The is_hidden flag is now set on this portfolio entry. Frontend filtering of hidden items is tracked separately.')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Hide portfolio image failed', [
                'profile_id' => $profile->id,
                'image_index' => $index,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not hide image')
                ->danger()
                ->send();
        }
    }

    private function doForceDeleteImage(DesignerProfile $profile, int $index): void
    {
        $images = is_array($profile->portfolio_images) ? $profile->portfolio_images : [];

        if (! array_key_exists($index, $images)) {
            FilamentNotification::make()
                ->title('Image index out of range')
                ->danger()
                ->send();

            return;
        }

        try {
            $deletedUrl = $images[$index]['url'] ?? null;
            array_splice($images, $index, 1);

            // Re-index `order` values to match new positions (mirrors
            // PortfolioService::removeImage convention).
            foreach ($images as $i => &$image) {
                $image['order'] = $i;
            }
            unset($image);

            $profile->update(['portfolio_images' => $images]);
            $profile->recalculateCompleteness();

            $this->logAdminAction('designer.portfolio_image_force_deleted', $profile, [
                'image_index' => $index,
                'image_url' => $deletedUrl,
            ]);

            FilamentNotification::make()
                ->title('Image removed from portfolio')
                ->body('ImageKit asset will be purged on the next weekly orphan-cleanup cron run.')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Force-delete portfolio image failed', [
                'profile_id' => $profile->id,
                'image_index' => $index,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not delete image')
                ->danger()
                ->send();
        }
    }

    private function doHardDelete(DesignerProfile $profile, string $reason): void
    {
        try {
            $cancelled = 0;
            $cancelFailures = 0;
            $orderService = app(OrderService::class);
            // OrderService::cancelOrder requires the actor to be a participant
            // of the order (assertParticipant in OrderService.php). Admin isn't
            // - so we cancel as the designer (who IS a participant). The
            // audit_logs row above records the admin as the actor for the
            // hard-delete itself, plus the order's cancel_reason carries the
            // admin context for cross-reference.
            $designerActor = $profile->user;

            DB::transaction(function () use ($profile, $reason, $designerActor, $orderService, &$cancelled, &$cancelFailures): void {
                // Cancel every active order. Any status that's not terminal
                // (Delivered / Cancelled / Declined) gets the cascade.
                // Note: array_diff would coerce enum cases to strings and blow
                // up - filter by identity instead.
                $terminal = [OrderStatus::Delivered, OrderStatus::Cancelled, OrderStatus::Declined];
                $activeStatusValues = array_values(array_map(
                    fn (OrderStatus $s) => $s->value,
                    array_filter(OrderStatus::cases(), fn (OrderStatus $s) => ! in_array($s, $terminal, true)),
                ));

                $orders = Order::query()
                    ->where('designer_id', $profile->user_id)
                    ->whereIn('status', $activeStatusValues)
                    ->get();

                foreach ($orders as $order) {
                    try {
                        $orderService->cancelOrder($order, $designerActor, "Designer profile hard-deleted by admin: {$reason}");
                        $cancelled++;
                    } catch (Throwable $e) {
                        $cancelFailures++;
                        Log::warning('Order cancel failed during designer hard-delete', [
                            'order_id' => $order->id,
                            'profile_id' => $profile->id,
                            'exception' => $e->getMessage(),
                        ]);
                    }
                }

                $profile->delete();
            });

            $this->logAdminAction('designer.hard_deleted', $profile, [
                'reason' => $reason,
                'orders_cancelled' => $cancelled,
                'cancel_failures' => $cancelFailures,
            ]);

            FilamentNotification::make()
                ->title('Designer profile hard-deleted')
                ->body("Cancelled {$cancelled} active order(s)".($cancelFailures > 0 ? ", {$cancelFailures} cancel failure(s) - see laravel.log." : '.'))
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Designer hard-delete failed', [
                'profile_id' => $profile->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not hard-delete designer')
                ->body('No changes saved (transaction rolled back).')
                ->danger()
                ->send();
        }
    }

    private function doRestore(DesignerProfile $profile): void
    {
        try {
            $profile->restore();

            $this->logAdminAction('designer.restored', $profile, []);

            FilamentNotification::make()
                ->title('Designer profile restored')
                ->body('Note: orders that were cancelled during the original hard-delete remain cancelled.')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Log::error('Designer restore failed', [
                'profile_id' => $profile->id,
                'actor_id' => Auth::id(),
                'exception' => $e->getMessage(),
            ]);

            FilamentNotification::make()
                ->title('Could not restore profile')
                ->danger()
                ->send();
        }
    }

    /**
     * Build a Select->options() array of "Image N (caption)" labels.
     *
     * @return array<int, string>
     */
    private static function portfolioOptions(DesignerProfile $profile): array
    {
        $images = is_array($profile->portfolio_images) ? $profile->portfolio_images : [];
        $options = [];

        foreach ($images as $index => $image) {
            $caption = $image['caption'] ?? '(no caption)';
            $hidden = ($image['is_hidden'] ?? false) ? ' - already hidden' : '';
            $options[$index] = sprintf('Image %d - %s%s', $index + 1, $caption, $hidden);
        }

        return $options;
    }
}
