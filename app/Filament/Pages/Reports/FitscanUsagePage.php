<?php

declare(strict_types=1);

namespace App\Filament\Pages\Reports;

use App\Services\Fitscan\FitscanService;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * AD-NIDLO-RPT-07 / QA-AD-RPT-006 — Fitscan usage report. Per-day
 * measurement counts + latency + error breakdown over the trailing
 * window. Anthropic spend is intentionally NOT pulled (the QA row says
 * "link out to console") — the footer carries a link to Anthropic's
 * billing page; we don't reimplement their dashboard.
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
}
