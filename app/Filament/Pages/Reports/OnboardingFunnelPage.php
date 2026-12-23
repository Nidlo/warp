<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Concerns\LogsAdminActions;
use App\Enums\PaymentStatus;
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
 * Per-week signup cohort funnel. For each signup-week in
 * the chosen range, count distinct users who reached each stage:
 *   1. Signed up (users.created_at)
 *   2. Onboarded (users.onboarded_at IS NOT NULL)
 *   3. First commission (orders.client_id pointing at the user)
 *   4. First payment-success (payments.payer_id, status=success)
 *
 * The report doesn't constrain the stage timestamps to within the same
 * week as signup - what we want is the cohort's lifetime conversion at
 * report-generation time, not "how many signed up + onboarded in the
 * SAME week" (which is brittle for users who sign up Sunday and onboard
 * Monday). Postgres `FILTER` aggregates + EXISTS subqueries keep the SQL
 * to a single round-trip.
 */
class OnboardingFunnelPage extends Page implements HasForms
{
    use InteractsWithForms;
    use LogsAdminActions;

    protected static ?string $navigationIcon = 'heroicon-o-funnel';

    protected static ?string $navigationGroup = 'Reports';

    protected static ?string $navigationLabel = 'Onboarding funnel';

    protected static ?int $navigationSort = 3;

    protected static string $view = 'filament.pages.reports.onboarding-funnel';

    protected static ?string $slug = 'reports/onboarding-funnel';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function canAccess(): bool
    {
        // Funnel reads payment counts - gate on payment.view like
        // DailyRevenuePage so finance + super-admin land here, support
        // doesn't.
        return Auth::user()?->can('payment.view') === true;
    }

    public function mount(): void
    {
        $this->form->fill([
            'from' => now()->subWeeks(12)->startOfWeek()->toDateString(),
            'until' => now()->endOfWeek()->toDateString(),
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

        $rows = DB::select('
            SELECT
                date_trunc(\'week\', u.created_at)::date AS cohort_week,
                COUNT(*) AS signups,
                COUNT(*) FILTER (WHERE u.onboarded_at IS NOT NULL) AS onboarded,
                COUNT(*) FILTER (WHERE EXISTS (
                    SELECT 1 FROM orders o WHERE o.client_id = u.id
                )) AS first_commission,
                COUNT(*) FILTER (WHERE EXISTS (
                    SELECT 1 FROM payments p WHERE p.payer_id = u.id AND p.status = ?
                )) AS first_payment_success
            FROM users u
            WHERE u.created_at BETWEEN ? AND ?
              AND u.deleted_at IS NULL
            GROUP BY cohort_week
            ORDER BY cohort_week DESC
        ', [
            PaymentStatus::Success->value,
            $from->copy()->startOfDay(),
            $until->copy()->endOfDay(),
        ]);

        return collect($rows)->map(function (object $r): array {
            $signups = (int) $r->signups;
            $onboarded = (int) $r->onboarded;
            $firstCommission = (int) $r->first_commission;
            $firstPayment = (int) $r->first_payment_success;

            return [
                'cohort_week' => (string) $r->cohort_week,
                'signups' => $signups,
                'onboarded' => $onboarded,
                'first_commission' => $firstCommission,
                'first_payment_success' => $firstPayment,
                'pct_onboarded' => $this->pct($onboarded, $signups),
                'pct_first_commission' => $this->pct($firstCommission, $signups),
                'pct_first_payment' => $this->pct($firstPayment, $signups),
                'dropoff_after_signup' => max(0, $signups - $onboarded),
                'dropoff_after_onboarding' => max(0, $onboarded - $firstCommission),
                'dropoff_after_commission' => max(0, $firstCommission - $firstPayment),
            ];
        })->all();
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
        $filename = 'onboarding-funnel-'.now()->toDateString().'.csv';

        try {
            $this->logAdminAction('report.exported', null, [
                'page' => 'onboarding_funnel',
                'filters' => [
                    'from' => $this->data['from'] ?? null,
                    'until' => $this->data['until'] ?? null,
                ],
                'row_count' => count($rows),
            ]);
        } catch (Throwable $e) {
            Log::error('Audit log for onboarding-funnel export failed', ['exception' => $e->getMessage()]);
        }

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'cohort_week',
                'signups', 'onboarded', 'first_commission', 'first_payment_success',
                'pct_onboarded', 'pct_first_commission', 'pct_first_payment',
                'dropoff_after_signup', 'dropoff_after_onboarding', 'dropoff_after_commission',
            ]);
            foreach ($rows as $r) {
                fputcsv($out, [
                    $r['cohort_week'],
                    $r['signups'], $r['onboarded'], $r['first_commission'], $r['first_payment_success'],
                    $r['pct_onboarded'], $r['pct_first_commission'], $r['pct_first_payment'],
                    $r['dropoff_after_signup'], $r['dropoff_after_onboarding'], $r['dropoff_after_commission'],
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    private function pct(int $numerator, int $denominator): string
    {
        if ($denominator === 0) {
            return '-';
        }

        return number_format(($numerator / $denominator) * 100, 1).'%';
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveRange(): array
    {
        $from = ! empty($this->data['from'])
            ? Carbon::parse((string) $this->data['from'])
            : now()->subWeeks(12)->startOfWeek();

        $until = ! empty($this->data['until'])
            ? Carbon::parse((string) $this->data['until'])
            : now()->endOfWeek();

        if ($from->greaterThan($until)) {
            [$from, $until] = [$until, $from];
        }

        return [$from, $until];
    }
}
