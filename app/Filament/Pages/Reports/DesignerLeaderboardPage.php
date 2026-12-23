<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Concerns\LogsAdminActions;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Filament\Resources\PaymentResource;
use App\Models\Order;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Top-50 designer leaderboard. Ranks designers by orders
 * delivered in the date range, plus rating, on-time rate, gross GHS and
 * payout net. Joins orders -> users -> designer_profiles in a single
 * query; aggregates per-designer using collection groupBy.
 */
class DesignerLeaderboardPage extends Page implements HasForms
{
    use InteractsWithForms;
    use LogsAdminActions;

    protected static ?string $navigationIcon = 'heroicon-o-trophy';

    protected static ?string $navigationGroup = 'Reports';

    protected static ?string $navigationLabel = 'Designer leaderboard';

    protected static ?int $navigationSort = 2;

    protected static string $view = 'filament.pages.reports.designer-leaderboard';

    protected static ?string $slug = 'reports/designer-leaderboard';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        return Auth::user()?->can('payment.view') === true;
    }

    public function mount(): void
    {
        $this->form->fill([
            'from' => now()->subDays(90)->toDateString(),
            'until' => now()->toDateString(),
            'country_code' => null,
        ]);
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            DatePicker::make('from')
                ->label('Completed from')
                ->required()
                ->live()
                ->afterStateUpdated(fn (DatePicker $component): array => $component->getContainer()->validate()),
            DatePicker::make('until')
                ->label('Completed until')
                ->required()
                ->live()
                ->afterStateUpdated(fn (DatePicker $component): array => $component->getContainer()->validate()),
            Select::make('country_code')
                ->label('Country')
                ->options(fn (): array => User::query()
                    ->whereNotNull('country_code')
                    ->distinct()
                    ->pluck('country_code', 'country_code')
                    ->toArray())
                ->placeholder('All countries')
                ->live(),
        ])->statePath('data')->columns(3);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRows(): array
    {
        [$from, $until] = $this->resolveRange();

        // Designer-complete window: Ready counts because the designer
        // finished the garment, the client just hasn't confirmed yet.
        // Range filters on ready_at so the leaderboard measures the
        // designer's punctuality, not the client's confirmation latency.
        $orders = Order::query()
            ->whereIn('status', [
                OrderStatus::Ready->value,
                OrderStatus::Delivered->value,
            ])
            ->whereBetween('ready_at', [$from->copy()->startOfDay(), $until->copy()->endOfDay()])
            ->with([
                'designer:id,first_name,last_name,country_code',
                'designer.designerProfile:user_id,display_name,rating_avg,total_reviews',
                'payments' => fn ($q) => $q->where('status', PaymentStatus::Success->value),
                'payouts' => fn ($q) => $q->where('status', PayoutStatus::Success->value),
            ])
            ->get();

        // Optional country filter applied in PHP (fewer rows post-status-filter than pre)
        $country = $this->data['country_code'] ?? null;
        if (! empty($country)) {
            $orders = $orders->filter(fn (Order $o) => $o->designer?->country_code === $country);
        }

        $byDesigner = $orders->groupBy('designer_id');

        $rows = [];
        foreach ($byDesigner as $designerId => $set) {
            /** @var Order $first */
            $first = $set->first();
            $designer = $first->designer;
            if ($designer === null) {
                continue;
            }

            $graceHours = (int) config('designer_stats.on_time.grace_hours', 48);
            $totalCompleted = $set->count();
            $onTime = $set->filter(function (Order $o) use ($graceHours): bool {
                $readyAt = $o->ready_at;
                $deadline = $o->deadline;
                if (! $readyAt instanceof \Illuminate\Support\Carbon
                    || ! $deadline instanceof \Illuminate\Support\Carbon) {
                    return false;
                }

                return $readyAt->lessThanOrEqualTo($deadline->copy()->addHours($graceHours));
            })->count();
            $onTimeRate = $totalCompleted > 0 ? $onTime / $totalCompleted : 0.0;

            $grossPesewas = (int) $set->sum(fn (Order $o) => $o->payments->sum('amount'));
            $netPayoutPesewas = (int) $set->sum(fn (Order $o) => $o->payouts->sum('net_amount'));

            $rows[] = [
                'designer_id' => $designerId,
                'display_name' => $designer->designerProfile?->display_name ?? trim(($designer->first_name ?? '').' '.($designer->last_name ?? '')),
                'country_code' => $designer->country_code,
                'orders_completed' => $totalCompleted,
                'on_time_rate' => round($onTimeRate, 4),
                'on_time_pct' => round($onTimeRate * 100, 1).'%',
                'rating_avg' => $designer->designerProfile?->rating_avg !== null
                    ? number_format((float) $designer->designerProfile->rating_avg, 2)
                    : '-',
                'gross_pesewas' => $grossPesewas,
                'gross_ghs' => PaymentResource::formatGhs($grossPesewas),
                'payout_net_pesewas' => $netPayoutPesewas,
                'payout_net_ghs' => PaymentResource::formatGhs($netPayoutPesewas),
            ];
        }

        // Sort by orders_completed desc; cap at 50
        usort($rows, fn ($a, $b) => $b['orders_completed'] <=> $a['orders_completed']);

        return array_slice($rows, 0, 50);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export_csv')
                ->label('Export CSV')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn (): StreamedResponse => $this->exportCsv()),
        ];
    }

    private function exportCsv(): StreamedResponse
    {
        $rows = $this->getRows();
        $filename = 'designer-leaderboard-'.now()->toDateString().'.csv';

        try {
            $this->logAdminAction('report.exported', null, [
                'page' => 'designer_leaderboard',
                'filters' => [
                    'from' => $this->data['from'] ?? null,
                    'until' => $this->data['until'] ?? null,
                    'country_code' => $this->data['country_code'] ?? null,
                ],
                'row_count' => count($rows),
            ]);
        } catch (Throwable $e) {
            Log::error('Audit log for report export failed', ['exception' => $e->getMessage()]);
        }

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['display_name', 'country_code', 'orders_completed', 'on_time_pct', 'rating_avg', 'gross_ghs', 'payout_net_ghs']);
            foreach ($rows as $r) {
                fputcsv($out, [
                    $r['display_name'],
                    $r['country_code'],
                    $r['orders_completed'],
                    $r['on_time_pct'],
                    $r['rating_avg'],
                    $r['gross_ghs'],
                    $r['payout_net_ghs'],
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveRange(): array
    {
        $from = ! empty($this->data['from'])
            ? Carbon::parse((string) $this->data['from'])
            : now()->subDays(90);

        $until = ! empty($this->data['until'])
            ? Carbon::parse((string) $this->data['until'])
            : now();

        if ($from->greaterThan($until)) {
            [$from, $until] = [$until, $from];
        }

        return [$from, $until];
    }
}
