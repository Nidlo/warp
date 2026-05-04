<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Models\AuditLog;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * AD-NIDLO-DASHBOARD-10 — A "did I do this?" trail for the current admin.
 * Surfaces the last 10 entries from `audit_logs` keyed on the actor so a
 * support agent can quickly recall what they touched in this session.
 */
class MyRecentActionsWidget extends Widget
{
    protected static string $view = 'filament.widgets.my-recent-actions';

    protected static ?int $sort = 7;

    protected int|string|array $columnSpan = ['md' => 1, 'xl' => 1];

    public function getHeading(): string|Htmlable|null
    {
        return 'My recent actions';
    }

    /**
     * @return Collection<int, AuditLog>
     */
    protected function getRecentActions(): Collection
    {
        $actorId = Auth::id();

        if ($actorId === null) {
            return AuditLog::query()->whereRaw('1 = 0')->get();
        }

        return AuditLog::query()
            ->where('actor_id', $actorId)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        return [
            'actions' => $this->getRecentActions(),
        ];
    }
}
