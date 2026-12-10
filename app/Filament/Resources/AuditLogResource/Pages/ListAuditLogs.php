<?php

declare(strict_types=1);

namespace App\Filament\Resources\AuditLogResource\Pages;

use App\Concerns\LogsAdminActions;
use App\Filament\Resources\AuditLogResource;
use App\Models\AuditLog;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ListAuditLogs extends ListRecords
{
    use LogsAdminActions;

    protected static string $resource = AuditLogResource::class;

    protected function getHeaderActions(): array
    {
        // No create - audit_logs is write-only via LogsAdminActions trait.
        // Export is the only header action: date-range CSV / JSONL download.
        return [
            $this->exportAuditLogAction(),
        ];
    }

    /**
     * QA-AD-AUDIT-007 - Manual date-range audit-log export. Streamed so a
     * 90-day range over a busy quarter doesn't blow PHP memory. Format
     * choice (CSV / JSONL) lets the operator drop the file straight into
     * either spreadsheets or the same JSONL shape we'll use for the daily
     * B2 backup once OPS-04 lands. Audit-logs the export itself with row
     * count + filter range so two admins racing the same query trail clearly.
     */
    private function exportAuditLogAction(): Action
    {
        return Action::make('export_audit_log')
            ->label('Export logs')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->visible(fn (): bool => Auth::user()?->can('viewAny', AuditLog::class) === true)
            ->form([
                DatePicker::make('from')
                    ->label('From')
                    ->required()
                    ->default(now()->subDays(7)->toDateString()),
                DatePicker::make('until')
                    ->label('Until')
                    ->required()
                    ->default(now()->toDateString()),
                Radio::make('format')
                    ->label('Format')
                    ->options([
                        'csv' => 'CSV (spreadsheet)',
                        'jsonl' => 'JSONL (one record per line)',
                    ])
                    ->default('csv')
                    ->required(),
            ])
            ->action(fn (array $data): StreamedResponse => $this->doExport($data));
    }

    /**
     * @param  array{from: string, until: string, format: string}  $data
     */
    private function doExport(array $data): StreamedResponse
    {
        $from = Carbon::parse($data['from'])->startOfDay();
        $until = Carbon::parse($data['until'])->endOfDay();
        if ($from->greaterThan($until)) {
            [$from, $until] = [$until, $from];
        }
        $format = $data['format'] === 'jsonl' ? 'jsonl' : 'csv';

        // chunkById streams in batches; suitable for very large ranges
        // without holding the full resultset in memory.
        $rowCount = AuditLog::query()
            ->whereBetween('created_at', [$from, $until])
            ->count();

        try {
            $this->logAdminAction('audit_log.exported', null, [
                'from' => $from->toIso8601String(),
                'until' => $until->toIso8601String(),
                'format' => $format,
                'row_count' => $rowCount,
            ]);
        } catch (Throwable $e) {
            // Don't block the download on a logging hiccup; just record it.
            Log::error('Audit-log export trail write failed', [
                'exception' => $e->getMessage(),
            ]);
        }

        $filename = sprintf(
            'audit-log-%s-to-%s.%s',
            $from->toDateString(),
            $until->toDateString(),
            $format,
        );

        $contentType = $format === 'jsonl' ? 'application/x-ndjson' : 'text/csv';

        return response()->streamDownload(
            function () use ($from, $until, $format): void {
                $out = fopen('php://output', 'w');

                if ($format === 'csv') {
                    fputcsv($out, [
                        'id', 'created_at', 'actor_id', 'action',
                        'subject_type', 'subject_id', 'ip', 'user_agent', 'metadata',
                    ]);
                }

                AuditLog::query()
                    ->whereBetween('created_at', [$from, $until])
                    ->orderBy('created_at')
                    ->chunkById(500, function ($logs) use ($out, $format): void {
                        foreach ($logs as $log) {
                            if ($format === 'csv') {
                                fputcsv($out, [
                                    $log->id,
                                    $log->created_at?->toIso8601String(),
                                    $log->actor_id,
                                    $log->action,
                                    $log->subject_type,
                                    $log->subject_id,
                                    $log->ip,
                                    $log->user_agent,
                                    json_encode($log->metadata ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                                ]);
                            } else {
                                fwrite($out, json_encode([
                                    'id' => $log->id,
                                    'created_at' => $log->created_at?->toIso8601String(),
                                    'actor_id' => $log->actor_id,
                                    'action' => $log->action,
                                    'subject_type' => $log->subject_type,
                                    'subject_id' => $log->subject_id,
                                    'ip' => $log->ip,
                                    'user_agent' => $log->user_agent,
                                    'metadata' => $log->metadata,
                                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
                            }
                        }
                    });

                fclose($out);
            },
            $filename,
            ['Content-Type' => $contentType],
        );
    }
}
