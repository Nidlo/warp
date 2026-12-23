<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Services\Fitscan\FitscanService;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Pages\Page;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;

/**
 * Fitscan usage report. Per-day measurement counts + latency + error
 * breakdown over the trailing window. Anthropic spend is intentionally
 * NOT pulled - the footer carries a link to Anthropic's billing page so
 * there is one source of truth; we don't reimplement their dashboard.
 */
class FitscanUsagePage extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-chart-pie';

    protected static ?string $navigationGroup = 'Reports';

    protected static ?string $navigationLabel = 'Fitscan usage';

    protected static ?int $navigationSort = 5;

    protected static string $view = 'filament.pages.reports.fitscan-usage';

    protected static ?string $slug = 'reports/fitscan-usage';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        return Auth::user()?->hasRole('super-admin') === true;
    }

    public function mount(): void
    {
        $this->form->fill(['days' => 30]);
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            Select::make('days')
                ->label('Window')
                ->options([
                    '7' => 'Last 7 days',
                    '14' => 'Last 14 days',
                    '30' => 'Last 30 days',
                    '60' => 'Last 60 days',
                    '90' => 'Last 90 days',
                    '180' => 'Last 180 days',
                    '365' => 'Last year',
                ])
                ->default('30')
                ->live(),
        ])->statePath('data');
    }

    /**
     * @return array<string, mixed>
     */
    public function getUsage(): array
    {
        $days = (int) ($this->data['days'] ?? 30);

        return app(FitscanService::class)->usage($days);
    }

    /**
     * Summary cards for a reachable usage payload; the error rate turns
     * danger at 5% so a failing pipeline stands out.
     *
     * @param  array<string, mixed>  $usage
     * @return list<Stat>
     */
    public function getSummaryStats(array $usage): array
    {
        $errorRate = (float) $usage['error_rate'];
        $latency = fn (mixed $ms): string => $ms === null ? '-' : number_format((int) $ms).' ms';

        return [
            Stat::make('Total runs', number_format((int) $usage['total_measurements'])),
            Stat::make('Successful', number_format((int) $usage['successful_measurements'])),
            Stat::make('Error rate', number_format($errorRate * 100, 1).'%')
                ->color($errorRate >= 0.05 ? 'danger' : 'success'),
            Stat::make('Avg latency', $latency($usage['avg_latency_ms'])),
            Stat::make('p95 latency', $latency($usage['p95_latency_ms'])),
        ];
    }
}
