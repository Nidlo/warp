<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Resources\UserResource\Pages\ViewUser;
use App\Filament\Resources\UserResource\RelationManagers\ClientOrdersRelationManager;
use App\Jobs\PurgeUserCascadeJob;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['user.view', 'user.deactivate', 'user.impersonate'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);

    $support = Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    $support->syncPermissions(['user.view', 'user.deactivate']);

    $moderator = Role::firstOrCreate(['name' => 'moderator', 'guard_name' => 'web']);
    $moderator->syncPermissions(['user.view']); // read-only for tests

    Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->support = User::factory()->create();
    $this->support->assignRole('support');

    $this->moderator = User::factory()->create();
    $this->moderator->assignRole('moderator');

    $this->target = User::factory()->client()->create([
        'first_name' => 'Test',
        'last_name' => 'User',
        'trust_level' => 'new',
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

// ── List + filters (QA-AD-USER-001 + QA-AD-USER-008) ───────────────

it('eager-loads roles + designerProfile on the list query', function (): void {
    $records = UserResource::getEloquentQuery()->where('id', $this->target->id)->get();

    expect($records)->toHaveCount(1);
    expect($records->first()->relationLoaded('roles'))->toBeTrue();
    expect($records->first()->relationLoaded('designerProfile'))->toBeTrue();
});

it('renders the user list page including filter dropdowns', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListUsers::class)
        ->assertSuccessful();
});

// ── Suspend (QA-AD-USER-002) ──────────────────────────────────────

it('suspends a user, revokes tokens, and writes audit log', function (): void {
    $this->target->createToken('phone-app');
    $this->target->createToken('laptop');
    expect($this->target->tokens()->count())->toBe(2);

    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewUser::class, ['record' => $this->target->getKey()])
        ->callAction('suspend', data: ['reason' => 'Reported for fraud - investigating']);

    $fresh = $this->target->fresh();
    expect($fresh->deactivated_at)->not->toBeNull();
    expect($this->target->tokens()->count())->toBe(0);
    expect($fresh->session_generation)->toBe(1);
    // The acting admin's own session must survive suspending someone else.
    expect(auth()->check())->toBeTrue();

    $log = AuditLog::query()->where('action', 'user.suspended')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->support->id);
    expect($log->subject_type)->toBe(User::class);
    expect($log->subject_id)->toBe($this->target->id);
    expect($log->metadata['reason'])->toContain('fraud');
});

it('hides suspend action when user is already suspended', function (): void {
    $this->target->update(['deactivated_at' => now()]);

    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewUser::class, ['record' => $this->target->getKey()])
        ->assertActionHidden('suspend');
});

it('Policy refuses to suspend self for non-super-admin (Gate::before still grants for super-admin)', function (): void {
    // Policy intent: self-suspend is forbidden. Gate::before for super-admin
    // overrides this at runtime - that's a documented project decision.
    // Test the Policy method directly to lock the intent.
    $policy = new \App\Policies\UserPolicy;
    expect($policy->suspend($this->support, $this->support))->toBeFalse();
});

// ── Unsuspend (QA-AD-USER-003) ────────────────────────────────────

it('unsuspends a suspended user with audit log', function (): void {
    $this->target->update(['deactivated_at' => now(), 'deactivated_until' => now()->addDay()]);

    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewUser::class, ['record' => $this->target->getKey()])
        ->callAction('unsuspend');

    expect($this->target->fresh()->deactivated_at)->toBeNull();
    expect($this->target->fresh()->deactivated_until)->toBeNull();

    $log = AuditLog::query()->where('action', 'user.unsuspended')->first();
    expect($log)->not->toBeNull();
});

it('hides unsuspend action when user is not suspended', function (): void {
    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewUser::class, ['record' => $this->target->getKey()])
        ->assertActionHidden('unsuspend');
});

// ── Force-logout (QA-AD-USER-004) ─────────────────────────────────

it('force-logs-out without changing deactivated_at status', function (): void {
    $this->target->createToken('phone-app');
    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewUser::class, ['record' => $this->target->getKey()])
        ->callAction('force_logout');

    expect($this->target->tokens()->count())->toBe(0);
    expect($this->target->fresh()->deactivated_at)->toBeNull(); // still active
    expect($this->target->fresh()->session_generation)->toBe(1);
    expect(auth()->check())->toBeTrue();

    $log = AuditLog::query()->where('action', 'user.force_logout')->first();
    expect($log)->not->toBeNull();
});

// ── Trust level (QA-AD-USER-015) ──────────────────────────────────

it('updates trust_level and audit-logs the change', function (): void {
    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewUser::class, ['record' => $this->target->getKey()])
        ->callAction('trust_level', data: ['trust_level' => 'trusted']);

    expect($this->target->fresh()->trust_level)->toBe('trusted');

    $log = AuditLog::query()->where('action', 'user.trust_level_changed')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['previous'])->toBe('new');
    expect($log->metadata['new'])->toBe('trusted');
});

// ── GDPR export (QA-AD-USER-006) ──────────────────────────────────

it('produces a GDPR JSON export and audit-logs record counts', function (): void {
    $designer = User::factory()->designer()->create();
    Order::factory()->count(2)->create([
        'client_id' => $this->target->id,
        'designer_id' => $designer->id,
    ]);
    // Three payments (failed deposit, success deposit, pending balance)
    // mirrors a realistic trail and avoids violating the
    // payments_one_pending_per_phase partial unique index (BE-H4).
    $orderId = Order::query()->first()->id;
    Payment::factory()->paystack()->failed()->create([
        'order_id' => $orderId,
        'payer_id' => $this->target->id,
        'type' => 'deposit',
    ]);
    Payment::factory()->paystack()->success()->create([
        'order_id' => $orderId,
        'payer_id' => $this->target->id,
        'type' => 'deposit',
    ]);
    Payment::factory()->paystack()->create([
        'order_id' => $orderId,
        'payer_id' => $this->target->id,
        'type' => 'balance',
    ]);

    $this->actingAs($this->support);

    $response = Livewire\Livewire::test(ViewUser::class, ['record' => $this->target->getKey()])
        ->callAction('gdpr_export');

    $log = AuditLog::query()->where('action', 'user.gdpr_exported')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['record_counts']['orders_as_client'])->toBe(2);
    expect($log->metadata['record_counts']['payments'])->toBe(3);
});

// ── RTBF (QA-AD-USER-007) ─────────────────────────────────────────

it('starts RTBF for super-admin: deletes now and leaves anonymising to the end of the recovery window', function (): void {
    Queue::fake();

    $this->target->createToken('phone');
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewUser::class, ['record' => $this->target->getKey()])
        ->callAction('rtbf', data: [
            'reason' => 'Email request from user@example.test on 2026-05-04, identity verified via SMS code 123456.',
        ]);

    $fresh = User::withTrashed()->find($this->target->id);
    expect($fresh->deleted_at)->not->toBeNull();
    expect($this->target->tokens()->count())->toBe(0);

    // The user can still restore within 30 days, so nothing is anonymised yet.
    Queue::assertNotPushed(PurgeUserCascadeJob::class);
    expect($fresh->anonymized_at)->toBeNull();

    $log = AuditLog::query()->where('action', 'user.rtbf_initiated')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['reason'])->toContain('SMS code');
});

it('hides RTBF action for non-super-admin', function (): void {
    expect($this->support->can('rtbf', $this->target))->toBeFalse();
    expect($this->moderator->can('rtbf', $this->target))->toBeFalse();
});

it('Policy refuses RTBF on self even when caller has super-admin role', function (): void {
    // Same Gate::before override as suspend-self - Policy intent locked
    // here regardless of runtime super-admin bypass.
    $policy = new \App\Policies\UserPolicy;
    expect($policy->rtbf($this->admin, $this->admin))->toBeFalse();
});

// ── Permission denials ───────────────────────────────────────────

it('denies suspend to read-only moderator role', function (): void {
    expect($this->moderator->can('suspend', $this->target))->toBeFalse();
    expect($this->moderator->can('view', $this->target))->toBeTrue();
});

it('denies GDPR export and force-logout to moderator', function (): void {
    expect($this->moderator->can('gdprExport', $this->target))->toBeFalse();
    expect($this->moderator->can('forceLogout', $this->target))->toBeFalse();
});

it('grants every user ability to super-admin via Gate::before', function (): void {
    expect($this->admin->can('suspend', $this->target))->toBeTrue();
    expect($this->admin->can('rtbf', $this->target))->toBeTrue();
    expect($this->admin->can('gdprExport', $this->target))->toBeTrue();
    expect($this->admin->can('forceLogout', $this->target))->toBeTrue();
});

// ── Edit form respects immutables (QA-AD-USER-001) ───────────────

it('exposes only editable identity fields in the form (no phone, no email)', function (): void {
    $form = UserResource::form(new \Filament\Forms\Form(\Mockery::mock(\Filament\Forms\Contracts\HasForms::class)));

    $components = collect($form->getComponents())
        ->flatMap(fn ($c) => method_exists($c, 'getChildComponents') ? $c->getChildComponents() : [$c]);

    $names = $components
        ->map(fn ($c) => method_exists($c, 'getName') ? $c->getName() : null)
        ->filter()
        ->all();

    expect($names)->toContain('first_name', 'last_name', 'other_names', 'country_code');
    expect($names)->not->toContain('phone', 'email');
});

// ── No bulk actions ──────────────────────────────────────────────

it('exposes no bulk actions on UserResource', function (): void {
    expect(UserResource::table(
        new \Filament\Tables\Table(\Mockery::mock(\Filament\Tables\Contracts\HasTable::class))
    )->getBulkActions())->toBe([]);
});

it('shows active, suspended and deactivated account status badges', function (): void {
    $suspended = User::factory()->create(['deactivated_at' => now()]);
    $deactivated = User::factory()->create();
    $deactivated->delete();

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListUsers::class)
        ->filterTable('trashed', true)
        ->assertTableColumnStateSet('account_status', 'Active', $this->target)
        ->assertTableColumnStateSet('account_status', 'Suspended', $suspended)
        ->assertTableColumnStateSet('account_status', 'Deactivated', $deactivated);
});

it('renders a paused order on the user orders tab', function (): void {
    $designer = User::factory()->designer()->create();
    $order = Order::factory()->create([
        'client_id' => $this->target->id,
        'designer_id' => $designer->id,
        'status' => OrderStatus::Paused,
    ]);

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ClientOrdersRelationManager::class, [
        'ownerRecord' => $this->target,
        'pageClass' => ViewUser::class,
    ])
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$order])
        ->assertSeeHtml('fi-color-warning')
        ->assertSee('paused');
});

it('flags the country code as required on the user edit form', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(EditUser::class, ['record' => $this->target->getKey()])
        ->fillForm(['country_code' => null])
        ->call('save')
        ->assertHasFormErrors(['country_code' => 'required']);
});
