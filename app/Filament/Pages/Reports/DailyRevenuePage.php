<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Concerns\LogsAdminActions;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Filament\Resources\PaymentResource;
use App\Models\Payment;
use App\Models\Payout;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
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
 * Per-day revenue aggregates over a date range. Sums
 * gross / fees / net / refunds / order count straight from payments +
 * payouts (no caching layer; rebuild query each request - these reports
 * are low-volume / finance-only). Refunds in this schema are payments
 * with status=Refunded (no separate refunds table).
 */
class DailyRevenuePage extends Page implements HasForms
{
    use InteractsWithForms;
    use LogsAdminActions;

    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $navigationGroup = 'Reports';

    protected static ?string $navigationLabel = 'Daily revenue';

    protected static ?int $navigationSort = 1;

    protected static string $view = 'filament.pages.reports.daily-revenue';

    protected static ?string $slug = 'reports/daily-revenue';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        return Auth::user()?->can('payment.view') === true;
    }

    public function mount(): void
    {
        $this->form->fill([
            'from' => now()->subDays(30)->toDateString(),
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
    public function getRows(): array
    {
        [$from, $until] = $this->resolveRange();

        // Per-day gross + order count from successful payments
        $grossRows = Payment::query()
            ->where('status', PaymentStatus::Success->value)
            ->whereBetween('paid_at', [$from->copy()->startOfDay(), $until->copy()->endOfDay()])
            ->selectRaw("date_trunc('day', paid_at)::date as bucket, sum(amount) as gross, count(distinct order_id) as orders")
            ->groupBy('bucket')
            ->get()
            ->keyBy(fn ($r) => (string) $r->bucket);

        // Per-day platform fees + net payouts from successful payouts
        $payoutRows = Payout::query()
            ->where('status', PayoutStatus::Success->value)
            ->whereBetween('transferred_at', [$from->copy()->startOfDay(), $until->copy()->endOfDay()])
            ->selectRaw("date_trunc('day', transferred_at)::date as bucket, sum(platform_fee) as fees, sum(net_amount) as net")
            ->groupBy('bucket')
            ->get()
            ->keyBy(fn ($r) => (string) $r->bucket);

        // Per-day refunds (payments that ended in Refunded status, bucketed by refunded_at)
        $refundRows = Payment::query()
            ->where('status', PaymentStatus::Refunded->value)
            ->whereBetween('refunded_at', [$from->copy()->startOfDay(), $until->copy()->endOfDay()])
            ->selectRaw("date_trunc('day', refunded_at)::date as bucket, sum(amount) as refunds")
            ->groupBy('bucket')
            ->get()
            ->keyBy(fn ($r) => (string) $r->bucket);

        $rows = [];
        $cursor = $until->copy()->startOfDay();
        while ($cursor->greaterThanOrEqualTo($from->copy()->startOfDay())) {
            $key = $cursor->toDateString();
            $g = $grossRows->get($key);
            $p = $payoutRows->get($key);
            $r = $refundRows->get($key);

            $rows[] = [
                'date' => $key,
                'gross_pesewas' => (int) ($g->gross ?? 0),
                'orders' => (int) ($g->orders ?? 0),
                'fees_pesewas' => (int) ($p->fees ?? 0),
                'net_pesewas' => (int) ($p->net ?? 0),
                'refunds_pesewas' => (int) ($r->refunds ?? 0),
                'gross_ghs' => PaymentResource::formatGhs((int) ($g->gross ?? 0)),
                'fees_ghs' => PaymentResource::formatGhs((int) ($p->fees ?? 0)),
                'net_ghs' => PaymentResource::formatGhs((int) ($p->net ?? 0)),
                'refunds_ghs' => PaymentResource::formatGhs((int) ($r->refunds ?? 0)),
            ];

            $cursor->subDay();
        }

        return $rows;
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
        $filename = 'daily-revenue-'.now()->toDateString().'.csv';

        try {
            $this->logAdminAction('report.exported', null, [
                'page' => 'daily_revenue',
                'filters' => [
                    'from' => $this->data['from'] ?? null,
                    'until' => $this->data['until'] ?? null,
                ],
                'row_count' => count($rows),
            ]);
        } catch (Throwable $e) {
            Log::error('Audit log for report export failed', ['exception' => $e->getMessage()]);
        }

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['date', 'gross_ghs', 'orders', 'fees_ghs', 'net_ghs', 'refunds_ghs']);
            foreach ($rows as $r) {
                fputcsv($out, [
                    $r['date'],
                    $r['gross_ghs'],
                    $r['orders'],
                    $r['fees_ghs'],
                    $r['net_ghs'],
                    $r['refunds_ghs'],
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
            : now()->subDays(30);

        $until = ! empty($this->data['until'])
            ? Carbon::parse((string) $this->data['until'])
            : now();

        if ($from->greaterThan($until)) {
            [$from, $until] = [$until, $from];
        }

        return [$from, $until];
    }
}
