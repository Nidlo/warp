<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Concerns\LogsAdminActions;
use App\Models\Country;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Order distribution by client country + city. A choropleth-style
 * visualisation was considered, but a true map view needs a Leaflet/Mapbox install for ~5 active countries - overkill for
 * MVP. The operational value (where the orders are coming from) is
 * delivered just as well by ranking tables, which also expose drift over
 * time as new cities/countries enter the active set.
 */
class GeographicDistributionPage extends Page implements HasForms
{
    use InteractsWithForms;
    use LogsAdminActions;

    protected static ?string $navigationIcon = 'heroicon-o-globe-americas';

    protected static ?string $navigationGroup = 'Reports';

    protected static ?string $navigationLabel = 'Geographic distribution';

    protected static ?int $navigationSort = 4;

    protected static string $view = 'filament.pages.reports.geographic-distribution';

    protected static ?string $slug = 'reports/geographic-distribution';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        // Same gate as DailyRevenuePage / OnboardingFunnelPage.
        return Auth::user()?->can('payment.view') === true;
    }

    public function mount(): void
    {
        $this->form->fill([
            'from' => now()->subDays(90)->toDateString(),
            'until' => now()->toDateString(),
        ]);
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            DatePicker::make('from')
                ->label('From')
                ->required()
                ->live()
                ->afterStateUpdated(fn (DatePicker $component): array => $component->getContainer()->validate()),
            DatePicker::make('until')
                ->label('Until')
                ->required()
                ->live()
                ->afterStateUpdated(fn (DatePicker $component): array => $component->getContainer()->validate()),
        ])->statePath('data')->columns(2);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getCountryRows(): array
    {
        [$from, $until] = $this->resolveRange();

        $rows = DB::table('orders')
            ->join('users', 'users.id', '=', 'orders.client_id')
            ->whereBetween('orders.created_at', [$from->copy()->startOfDay(), $until->copy()->endOfDay()])
            ->whereNotNull('users.country_code')
            ->selectRaw('
                users.country_code AS country_code,
                count(*) AS order_count,
                count(DISTINCT orders.designer_id) AS distinct_designers,
                count(DISTINCT orders.client_id) AS distinct_clients
            ')
            ->groupBy('users.country_code')
            ->orderByDesc('order_count')
            ->get();

        $total = $rows->sum('order_count') ?: 1;
        $countries = Country::query()
            ->whereIn('iso2', $rows->pluck('country_code')->all())
            ->pluck('name', 'iso2');

        return $rows->map(fn (object $r): array => [
            'country_code' => $r->country_code,
            'country_name' => $countries[$r->country_code] ?? $r->country_code,
            'order_count' => (int) $r->order_count,
            'distinct_designers' => (int) $r->distinct_designers,
            'distinct_clients' => (int) $r->distinct_clients,
            'pct_of_total' => number_format(((int) $r->order_count / $total) * 100, 1).'%',
        ])->values()->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getCityRows(int $limit = 20): array
    {
        [$from, $until] = $this->resolveRange();

        $rows = DB::table('orders')
            ->join('users', 'users.id', '=', 'orders.client_id')
            ->whereBetween('orders.created_at', [$from->copy()->startOfDay(), $until->copy()->endOfDay()])
            ->whereNotNull('users.city')
            ->where('users.city', '!=', '')
            ->selectRaw('
                users.city AS city,
                users.country_code AS country_code,
                count(*) AS order_count,
                count(DISTINCT orders.designer_id) AS distinct_designers
            ')
            ->groupBy('users.city', 'users.country_code')
            ->orderByDesc('order_count')
            ->limit($limit)
            ->get();

        $total = DB::table('orders')
            ->join('users', 'users.id', '=', 'orders.client_id')
            ->whereBetween('orders.created_at', [$from->copy()->startOfDay(), $until->copy()->endOfDay()])
            ->whereNotNull('users.city')
            ->where('users.city', '!=', '')
            ->count() ?: 1;

        return $rows->map(fn (object $r): array => [
            'city' => $r->city,
            'country_code' => $r->country_code,
            'order_count' => (int) $r->order_count,
            'distinct_designers' => (int) $r->distinct_designers,
            'pct_of_total' => number_format(((int) $r->order_count / $total) * 100, 1).'%',
        ])->values()->all();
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
        $countryRows = $this->getCountryRows();
        $cityRows = $this->getCityRows(50);
        $filename = 'geographic-distribution-'.now()->toDateString().'.csv';

        try {
            $this->logAdminAction('report.exported', null, [
                'page' => 'geographic_distribution',
                'filters' => [
                    'from' => $this->data['from'] ?? null,
                    'until' => $this->data['until'] ?? null,
                ],
                'country_rows' => count($countryRows),
                'city_rows' => count($cityRows),
            ]);
        } catch (Throwable $e) {
            Log::error('Audit log for geographic-distribution export failed', ['exception' => $e->getMessage()]);
        }

        return response()->streamDownload(function () use ($countryRows, $cityRows): void {
            $out = fopen('php://output', 'w');

            fputcsv($out, ['# Orders by country']);
            fputcsv($out, ['country_code', 'country_name', 'order_count', 'distinct_designers', 'distinct_clients', 'pct_of_total']);
            foreach ($countryRows as $r) {
                fputcsv($out, [
                    $r['country_code'], $r['country_name'], $r['order_count'],
                    $r['distinct_designers'], $r['distinct_clients'], $r['pct_of_total'],
                ]);
            }

            fputcsv($out, []);
            fputcsv($out, ['# Orders by city (top 50)']);
            fputcsv($out, ['city', 'country_code', 'order_count', 'distinct_designers', 'pct_of_total']);
            foreach ($cityRows as $r) {
                fputcsv($out, [
                    $r['city'], $r['country_code'], $r['order_count'],
                    $r['distinct_designers'], $r['pct_of_total'],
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
