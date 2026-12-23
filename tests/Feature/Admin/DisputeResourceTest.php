<?php

declare(strict_types=1);

use App\Enums\DisputeResolution;
use App\Enums\DisputeStatus;
use App\Filament\Resources\DisputeResource;
use App\Filament\Resources\DisputeResource\Pages\ListDisputes;
use App\Filament\Resources\DisputeResource\Pages\ViewDispute;
use App\Filament\Resources\DisputeResource\RelationManagers\DisputeEvidenceRelationManager;
use App\Models\AuditLog;
use App\Models\Dispute;
use App\Models\DisputeEvidence;
use App\Models\Order;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['user.view', 'dispute.view', 'dispute.resolve'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    $support = Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    $support->syncPermissions(['user.view', 'dispute.view', 'dispute.resolve']);
    $moderator = Role::firstOrCreate(['name' => 'moderator', 'guard_name' => 'web']);
    $moderator->syncPermissions([]); // no dispute.view

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');
    $this->support = User::factory()->create();
    $this->support->assignRole('support');
    $this->moderator = User::factory()->create();
    $this->moderator->assignRole('moderator');

    $this->client = User::factory()->client()->create();
    $this->designer = User::factory()->designer()->create();
    $this->order = Order::factory()->create([
        'client_id' => $this->client->id,
        'designer_id' => $this->designer->id,
    ]);

    $this->dispute = Dispute::factory()->open()->create([
        'order_id' => $this->order->id,
        'opened_by' => $this->client->id,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('eager-loads order + openedBy + assignedTo on the list query', function (): void {
    $records = DisputeResource::getEloquentQuery()->where('id', $this->dispute->id)->get();

    expect($records->first()->relationLoaded('order'))->toBeTrue();
    expect($records->first()->relationLoaded('openedBy'))->toBeTrue();
    expect($records->first()->relationLoaded('assignedTo'))->toBeTrue();
});

it('exposes only index + view pages and no bulk actions', function (): void {
    expect(array_keys(DisputeResource::getPages()))->toBe(['index', 'view']);

    expect(DisputeResource::table(
        new \Filament\Tables\Table(\Mockery::mock(\Filament\Tables\Contracts\HasTable::class))
    )->getBulkActions())->toBe([]);
});

it('renders the dispute list for support role', function (): void {
    $this->actingAs($this->support);

    Livewire\Livewire::test(ListDisputes::class)
        ->assertCanSeeTableRecords([$this->dispute]);
});

it('filters by status', function (): void {
    $resolvedDispute = Dispute::factory()->resolved()->create([
        'order_id' => $this->order->id,
        'opened_by' => $this->client->id,
    ]);

    $this->actingAs($this->support);

    Livewire\Livewire::test(ListDisputes::class)
        ->filterTable('status', DisputeStatus::Open->value)
        ->assertCanSeeTableRecords([$this->dispute])
        ->assertCanNotSeeTableRecords([$resolvedDispute]);
});

it('audit-logs the resolve action', function (): void {
    $this->actingAs($this->admin);
    $investigating = Dispute::factory()->investigating()->create([
        'order_id' => $this->order->id,
        'opened_by' => $this->client->id,
    ]);

    Livewire\Livewire::test(ViewDispute::class, ['record' => $investigating->getKey()])
        ->callAction('resolve', data: [
            'resolution' => DisputeResolution::NoAction->value,
            'notes' => 'Investigation complete; no fault on either side.',
        ]);

    $log = AuditLog::query()->where('action', 'dispute.resolved')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->admin->id);
    expect($investigating->fresh()->status)->toBe(DisputeStatus::Resolved);
});

it('hides the resolve action when dispute is already resolved', function (): void {
    $this->actingAs($this->admin);
    $resolved = Dispute::factory()->resolved()->create([
        'order_id' => $this->order->id,
        'opened_by' => $this->client->id,
    ]);

    Livewire\Livewire::test(ViewDispute::class, ['record' => $resolved->getKey()])
        ->assertActionHidden('resolve');
});

it('denies dispute view to moderator without dispute.view or user.view', function (): void {
    expect($this->moderator->can('viewAny', Dispute::class))->toBeFalse();
    expect($this->moderator->can('view', $this->dispute))->toBeFalse();

    expect($this->support->can('viewAny', Dispute::class))->toBeTrue();
    expect($this->admin->can('viewAny', Dispute::class))->toBeTrue();
});

it('denies dispute resolve to moderator (no dispute.resolve)', function (): void {
    expect($this->moderator->can('resolve', $this->dispute))->toBeFalse();
    expect($this->support->can('resolve', $this->dispute))->toBeTrue();
    expect($this->admin->can('resolve', $this->dispute))->toBeTrue();
});

it('shows image evidence as a thumbnail and keeps snapshot line breaks', function (): void {
    $image = DisputeEvidence::factory()->create([
        'dispute_id' => $this->dispute->id,
        'uploaded_by' => $this->client->id,
    ]);
    DisputeEvidence::factory()->messageSnapshot()->create([
        'dispute_id' => $this->dispute->id,
        'uploaded_by' => $this->client->id,
    ]);
    $this->actingAs($this->admin);

    Livewire\Livewire::test(DisputeEvidenceRelationManager::class, [
        'ownerRecord' => $this->dispute,
        'pageClass' => ViewDispute::class,
    ])
        ->assertSuccessful()
        ->assertSeeHtml('src="'.$image->imagekit_url.'"')
        ->assertSeeHtml('white-space: pre-wrap');
});
