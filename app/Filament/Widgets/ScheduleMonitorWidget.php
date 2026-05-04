<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use Filament\Widgets\Widget;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Support\Htmlable;

/**
 * AD-NIDLO-DASHBOARD-08 — Surfaces every artisan schedule task. The
 * `payouts:refund-unclaimed` job is the highest-stakes one (refunds clients
 * when designers don't claim payouts within 24h) — if it stops firing, the
 * red badge here is the first warning.
 */
class ScheduleMonitorWidget extends Widget
{
    protected static string $view = 'filament.widgets.schedule-monitor';

    protected static ?int $sort = 8;

    protected int|string|array $columnSpan = ['md' => 1, 'xl' => 1];

    public function getHeading(): string|Htmlable|null
    {
        return 'Scheduled tasks';
    }

    /**
     * @return list<array{command: string, expression: string, description: string|null}>
     */
    protected function getScheduledEvents(): array
    {
        $schedule = app(Schedule::class);

        return collect($schedule->events())
            ->map(fn (Event $event): array => [
                'command' => $this->commandLabel($event),
                'expression' => $event->expression,
                'description' => $event->description,
            ])
            ->all();
    }

    private function commandLabel(Event $event): string
    {
        if ($event->command === null) {
            return $event->description ?? '(closure)';
        }

        // The artisan binary path leaks into the command string — strip it
        // so the UI shows just the artisan signature.
        $cleaned = preg_replace('/^.+ artisan /', '', $event->command);

        return is_string($cleaned) ? trim($cleaned, "'\" ") : $event->command;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'events' => $this->getScheduledEvents(),
        ];
    }
}
