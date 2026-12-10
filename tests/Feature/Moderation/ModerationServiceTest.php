<?php

declare(strict_types=1);

use App\Enums\ReportCategory;
use App\Enums\ReportStatus;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Order;
use App\Models\Report;
use App\Models\Review;
use App\Models\User;
use App\Services\Moderation\ModerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->admin = User::factory()->create();
    $this->reporter = User::factory()->create();
    $this->target = User::factory()->create();
});

it('files a report and audit-logs report.filed', function (): void {
    $service = app(ModerationService::class);

    $report = $service->fileReport($this->target, $this->reporter, ReportCategory::Spam, 'Posted spam links repeatedly.');

    expect($report->status)->toBe(ReportStatus::Open);
    expect($report->target_type)->toBe(User::class);
    expect($report->target_id)->toBe($this->target->id);

    $log = AuditLog::query()->where('action', 'report.filed')->first();
    expect($log)->not->toBeNull();
});

it('hides a message and audit-logs message.hidden', function (): void {
    $service = app(ModerationService::class);
    $convo = Conversation::factory()->create();
    $message = Message::factory()->create([
        'conversation_id' => $convo->id,
        'sender_id' => $this->target->id,
        'is_hidden' => false,
    ]);

    $service->hideMessage($message, $this->admin, 'Profanity in message body.');

    expect($message->fresh()->is_hidden)->toBeTrue();
    expect($message->fresh()->hidden_by)->toBe($this->admin->id);

    $log = AuditLog::query()->where('action', 'message.hidden')->first();
    expect($log)->not->toBeNull();
});

it('hides a review by setting hidden_at and audit-logs review.hidden', function (): void {
    $service = app(ModerationService::class);
    $designer = User::factory()->designer()->create();
    $client = User::factory()->client()->create();
    $order = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);
    $review = Review::factory()->create([
        'order_id' => $order->id,
        'reviewer_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    $service->hideReview($review, $this->admin, 'Off-topic personal attack.');

    expect($review->fresh()->hidden_at)->not->toBeNull();
    expect($review->fresh()->hide_reason)->toContain('admin_action');

    $log = AuditLog::query()->where('action', 'review.hidden')->first();
    expect($log)->not->toBeNull();
});

it('warns a user and increments warning_count', function (): void {
    $service = app(ModerationService::class);

    $service->warnUser($this->target, $this->admin, 'First warning.');

    expect($this->target->fresh()->warning_count)->toBe(1);
    expect($this->target->fresh()->deactivated_at)->toBeNull();
});

it('auto-suspends on the third warning with a distinct audit log entry', function (): void {
    $service = app(ModerationService::class);

    $service->warnUser($this->target, $this->admin, 'First.');
    $service->warnUser($this->target, $this->admin, 'Second.');
    $service->warnUser($this->target, $this->admin, 'Third - should auto-suspend.');

    $fresh = $this->target->fresh();
    expect($fresh->warning_count)->toBe(3);
    expect($fresh->deactivated_at)->not->toBeNull();
    expect($fresh->deactivated_until)->not->toBeNull();

    $autoSuspendLog = AuditLog::query()->where('action', 'user.auto_suspended_3_warnings')->first();
    expect($autoSuspendLog)->not->toBeNull();
    expect($autoSuspendLog->metadata['warning_count'])->toBe(3);
});

it('writes a distinct audit key when suspending from moderation context', function (): void {
    $service = app(ModerationService::class);

    $service->suspendFromModeration($this->target, $this->admin, 'TOS violation per moderation review.');

    expect($this->target->fresh()->deactivated_at)->not->toBeNull();

    $log = AuditLog::query()->where('action', 'user.suspended_via_moderation')->first();
    expect($log)->not->toBeNull();
    // Distinct from a direct suspend
    $directSuspend = AuditLog::query()->where('action', 'user.suspended')->first();
    expect($directSuspend)->toBeNull();
});

it('resolves an open report and audit-logs report.resolved', function (): void {
    $service = app(ModerationService::class);
    $report = Report::factory()->open()->create([
        'reporter_id' => $this->reporter->id,
        'target_type' => User::class,
        'target_id' => $this->target->id,
    ]);

    $service->resolveReport($report, $this->admin, 'Reviewed; user has been warned.');

    expect($report->fresh()->status)->toBe(ReportStatus::Resolved);
    expect($report->fresh()->resolved_by)->toBe($this->admin->id);

    $log = AuditLog::query()->where('action', 'report.resolved')->first();
    expect($log)->not->toBeNull();
});

it('refuses to resolve a non-open report', function (): void {
    $service = app(ModerationService::class);
    $report = Report::factory()->resolved()->create([
        'reporter_id' => $this->reporter->id,
        'target_type' => User::class,
        'target_id' => $this->target->id,
    ]);

    expect(fn () => $service->resolveReport($report, $this->admin, 'attempt'))
        ->toThrow(RuntimeException::class);
});

it('dismisses an open report and audit-logs report.dismissed', function (): void {
    $service = app(ModerationService::class);
    $report = Report::factory()->open()->create([
        'reporter_id' => $this->reporter->id,
        'target_type' => User::class,
        'target_id' => $this->target->id,
    ]);

    $service->dismissReport($report, $this->admin, 'Not actionable; reporter has history of bad-faith reports.');

    expect($report->fresh()->status)->toBe(ReportStatus::Dismissed);

    $log = AuditLog::query()->where('action', 'report.dismissed')->first();
    expect($log)->not->toBeNull();
});
