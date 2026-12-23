<?php

declare(strict_types=1);

use App\Enums\DocumentStatus;
use App\Enums\NotificationType;
use App\Filament\Resources\VerificationDocumentResource;
use App\Filament\Resources\VerificationDocumentResource\Pages\ListVerificationDocuments;
use App\Filament\Resources\VerificationDocumentResource\Pages\ViewVerificationDocument;
use App\Models\AuditLog;
use App\Models\DesignerProfile;
use App\Models\Notification;
use App\Models\User;
use App\Models\VerificationDocument;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['verification.view', 'verification.approve', 'verification.reject'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);

    $support = Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    $support->syncPermissions(['verification.view', 'verification.approve', 'verification.reject']);

    Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'moderator', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->support = User::factory()->create();
    $this->support->assignRole('support');

    $this->designer = User::factory()->designer()->create(['is_verified' => false]);
    DesignerProfile::factory()->create(['user_id' => $this->designer->id]);

    // Filament view helpers (e.g. `filament()->getPanel(...)`) need a current
    // panel bound to the request - set it explicitly in tests since there's
    // no HTTP middleware kicking in.
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

// ── List query (QA-AD-VERIFY-001) ──────────────────────────────────

it('eager-loads user + reviewer and is sortable oldest-first', function (): void {
    VerificationDocument::factory()
        ->for($this->designer)
        ->count(3)
        ->sequence(
            ['created_at' => now()->subDays(2)],
            ['created_at' => now()->subDay()],
            ['created_at' => now()->subHour()],
        )
        ->create();

    $records = VerificationDocumentResource::getEloquentQuery()
        ->orderBy('created_at')
        ->get();

    expect($records)->toHaveCount(3);
    expect($records->first()->relationLoaded('user'))->toBeTrue();
    expect($records->first()->relationLoaded('reviewer'))->toBeTrue();
    // Oldest record first (drains the queue in arrival order)
    expect($records->first()->created_at->lt($records->last()->created_at))->toBeTrue();
});

// ── View page (QA-AD-VERIFY-002) ──────────────────────────────────

it('renders the detail view with full preview + designer context', function (): void {
    $document = VerificationDocument::factory()->for($this->designer)->create();

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewVerificationDocument::class, ['record' => $document->getKey()])
        ->assertSuccessful()
        ->assertSee('Designer')
        ->assertSee('Review trail');
});

// ── Approve (QA-AD-VERIFY-003) ────────────────────────────────────

it('approves a pending document and flips designer.is_verified', function (): void {
    $document = VerificationDocument::factory()->for($this->designer)->create();

    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewVerificationDocument::class, ['record' => $document->getKey()])
        ->callAction('approve');

    expect($document->fresh()->status)->toBe(DocumentStatus::Approved);
    expect($document->fresh()->reviewed_by)->toBe($this->support->id);
    expect($document->fresh()->reviewed_at)->not->toBeNull();
    expect($this->designer->fresh()->is_verified)->toBeTrue();
});

it('writes an audit_logs row with actor + action + subject when approved', function (): void {
    $document = VerificationDocument::factory()->for($this->designer)->create();

    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewVerificationDocument::class, ['record' => $document->getKey()])
        ->callAction('approve');

    $log = AuditLog::query()->where('action', 'verification.approved')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->support->id);
    expect($log->subject_type)->toBe(VerificationDocument::class);
    expect($log->subject_id)->toBe($document->id);
    expect($log->metadata['document_type'])->toBe($document->type->value);
});

it('dispatches an approval notification to the designer', function (): void {
    $document = VerificationDocument::factory()->for($this->designer)->create();

    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewVerificationDocument::class, ['record' => $document->getKey()])
        ->callAction('approve');

    $notification = Notification::query()
        ->where('user_id', $this->designer->id)
        ->where('type', NotificationType::VerificationApproved)
        ->first();
    expect($notification)->not->toBeNull();
    expect($notification->action_url)->toBe('/profile');
});

// ── Reject (QA-AD-VERIFY-004) ─────────────────────────────────────

it('rejects with required reason and persists composed reason', function (): void {
    $document = VerificationDocument::factory()->for($this->designer)->create();

    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewVerificationDocument::class, ['record' => $document->getKey()])
        ->callAction('reject', data: [
            'reason_code' => 'unreadable',
            'rejection_notes' => 'too dark, please retake',
        ]);

    $fresh = $document->fresh();
    expect($fresh->status)->toBe(DocumentStatus::Rejected);
    expect($fresh->rejection_reason)->toBe('unreadable: too dark, please retake');
    expect($fresh->reviewed_by)->toBe($this->support->id);
});

it('rejects with reason code only when notes are not required', function (): void {
    $document = VerificationDocument::factory()->for($this->designer)->create();

    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewVerificationDocument::class, ['record' => $document->getKey()])
        ->callAction('reject', data: [
            'reason_code' => 'expired',
            'rejection_notes' => null,
        ]);

    expect($document->fresh()->rejection_reason)->toBe('expired:');
});

it('refuses to reject when reason_code is "other" without notes', function (): void {
    $document = VerificationDocument::factory()->for($this->designer)->create();

    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewVerificationDocument::class, ['record' => $document->getKey()])
        ->callAction('reject', data: [
            'reason_code' => 'other',
            'rejection_notes' => '',
        ])
        ->assertHasActionErrors(['rejection_notes']);

    // Document should still be pending - rejection blocked by validation
    expect($document->fresh()->status)->toBe(DocumentStatus::Pending);
});

it('does NOT flip designer.is_verified on reject', function (): void {
    $document = VerificationDocument::factory()->for($this->designer)->create();

    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewVerificationDocument::class, ['record' => $document->getKey()])
        ->callAction('reject', data: [
            'reason_code' => 'wrong_type',
            'rejection_notes' => null,
        ]);

    expect($this->designer->fresh()->is_verified)->toBeFalse();
});

// ── Permission gates (QA-AD-VERIFY-006 + Policy coverage) ─────────

it('blocks viewAny for users without verification.view permission', function (): void {
    $document = VerificationDocument::factory()->for($this->designer)->create();
    $regular = User::factory()->client()->create();

    $this->actingAs($regular);

    expect($regular->can('viewAny', VerificationDocument::class))->toBeFalse();
    expect($regular->can('view', $document))->toBeFalse();
    expect($regular->can('approve', $document))->toBeFalse();
    expect($regular->can('reject', $document))->toBeFalse();
});

it('grants every permission to super-admin via Gate::before', function (): void {
    $document = VerificationDocument::factory()->for($this->designer)->create();

    expect($this->admin->can('viewAny', VerificationDocument::class))->toBeTrue();
    expect($this->admin->can('approve', $document))->toBeTrue();
    expect($this->admin->can('reject', $document))->toBeTrue();
    // Even delete is allowed via Gate::before for super-admin (Policy returns false otherwise)
    expect($this->admin->can('delete', $document))->toBeTrue();
});

it('grants approve + reject to support role', function (): void {
    $document = VerificationDocument::factory()->for($this->designer)->create();

    expect($this->support->can('view', $document))->toBeTrue();
    expect($this->support->can('approve', $document))->toBeTrue();
    expect($this->support->can('reject', $document))->toBeTrue();
});

// ── Status-machine guards ─────────────────────────────────────────

it('hides Approve and Reject actions on already-decided documents', function (): void {
    $document = VerificationDocument::factory()->for($this->designer)->approved()->create();

    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewVerificationDocument::class, ['record' => $document->getKey()])
        ->assertActionHidden('approve')
        ->assertActionHidden('reject');
});

// ── Regression: reviewer-options closure handles null name parts ──

it('renders reviewer filter options when an admin has null name parts', function (): void {
    // Real seed admins (e.g. created via php artisan make:filament-user) sometimes
    // have first_name = null. The original SelectFilter used relationship('reviewer',
    // 'first_name') which crashed Filament's Select::isOptionDisabled (label typehint
    // is string, not ?string). Regression coverage so this can't recur.
    $reviewerWithoutName = User::factory()->create([
        'first_name' => null,
        'last_name' => null,
        'other_names' => null,
        'email' => 'admin@nidlo.test',
    ]);
    $reviewerWithoutName->assignRole('super-admin');

    $document = VerificationDocument::factory()
        ->for($this->designer)
        ->create([
            'status' => DocumentStatus::Approved,
            'reviewed_at' => now(),
            'reviewed_by' => $reviewerWithoutName->id,
        ]);

    // Inline the same closure the filter uses - exercises the fallback chain.
    $options = User::query()
        ->whereIn(
            'id',
            VerificationDocument::query()
                ->whereNotNull('reviewed_by')
                ->select('reviewed_by'),
        )
        ->get()
        ->mapWithKeys(fn (User $u) => [
            $u->id => $u->full_name ?? $u->email ?? $u->phone ?? (string) $u->id,
        ])
        ->toArray();

    expect($options)->toHaveKey($reviewerWithoutName->id);
    expect($options[$reviewerWithoutName->id])->toBeString();
    expect($options[$reviewerWithoutName->id])->toBe('admin@nidlo.test');
});

// ── Bulk actions deliberately disabled ────────────────────────────

it('exposes no bulk actions on the list page', function (): void {
    expect(VerificationDocumentResource::table(
        new \Filament\Tables\Table(\Mockery::mock(\Filament\Tables\Contracts\HasTable::class))
    )->getBulkActions())->toBe([]);
});

it('shows a pending document with the info status badge', function (): void {
    VerificationDocument::factory()->for($this->designer)->create(['status' => DocumentStatus::Pending]);
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListVerificationDocuments::class)
        ->assertSuccessful()
        ->assertSeeHtml('fi-color-info');
});
