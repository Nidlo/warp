<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Filament\Resources\DesignerProfileResource;
use App\Filament\Resources\DesignerProfileResource\Pages\ListDesignerProfiles;
use App\Filament\Resources\DesignerProfileResource\Pages\ViewDesignerProfile;
use App\Models\AuditLog;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['user.view', 'user.deactivate'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    $support = Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    $support->syncPermissions(['user.view', 'user.deactivate']);

    $moderator = Role::firstOrCreate(['name' => 'moderator', 'guard_name' => 'web']);
    $moderator->syncPermissions(['user.view']);

    Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->support = User::factory()->create();
    $this->support->assignRole('support');

    $this->moderator = User::factory()->create();
    $this->moderator->assignRole('moderator');

    $this->designerUser = User::factory()->designer()->create();
    $this->profile = DesignerProfile::factory()->create([
        'user_id' => $this->designerUser->id,
        'display_name' => 'Test Designer',
        'pricing_min' => 50_000,
        'pricing_max' => 200_000,
        'specializations' => ['Wedding Dress', 'Kaba & Slit'],
        'portfolio_images' => [
            ['url' => 'https://ik.imagekit.io/snad/portfolio/1.jpg', 'thumbnail_url' => 'https://ik.imagekit.io/snad/portfolio/1_t.jpg', 'caption' => 'Bridal A', 'order' => 0],
            ['url' => 'https://ik.imagekit.io/snad/portfolio/2.jpg', 'thumbnail_url' => 'https://ik.imagekit.io/snad/portfolio/2_t.jpg', 'caption' => 'Kaba B', 'order' => 1],
            ['url' => 'https://ik.imagekit.io/snad/portfolio/3.jpg', 'thumbnail_url' => 'https://ik.imagekit.io/snad/portfolio/3_t.jpg', 'caption' => 'Suit C', 'order' => 2],
        ],
        'is_accepting_orders' => true,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

// ── List query (QA-AD-DESIGNER-001) ────────────────────────────────

it('eager-loads user + verification documents on the designer list query', function (): void {
    $records = DesignerProfileResource::getEloquentQuery()
        ->where('id', $this->profile->id)
        ->get();

    expect($records)->toHaveCount(1);
    expect($records->first()->relationLoaded('user'))->toBeTrue();
});

// ── Toggle accepting orders (QA-AD-DESIGNER-002) ───────────────────

it('toggles accepting-orders flag and audit-logs the change', function (): void {
    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewDesignerProfile::class, ['record' => $this->profile->getKey()])
        ->callAction('toggle_accepting');

    expect($this->profile->fresh()->is_accepting_orders)->toBeFalse();

    $log = AuditLog::query()->where('action', 'designer.accepting_toggled')->first();
    expect($log)->not->toBeNull();
    expect($log->actor_id)->toBe($this->support->id);
    expect($log->metadata['new_state'])->toBeFalse();
});

it('hides toggle-accepting action when designer profile is trashed', function (): void {
    $this->profile->delete();
    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewDesignerProfile::class, ['record' => $this->profile->getKey()])
        ->assertActionHidden('toggle_accepting');
});

// ── Edit pricing (QA-AD-DESIGNER-003) ─────────────────────────────

it('audit-logs pricing changes with before + after values via the Edit page', function (): void {
    $this->actingAs($this->support);

    Livewire\Livewire::test(\App\Filament\Resources\DesignerProfileResource\Pages\EditDesignerProfile::class, ['record' => $this->profile->getKey()])
        ->fillForm([
            'pricing_min' => 100_000, // GHS 1000
            'pricing_max' => 500_000, // GHS 5000
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->profile->fresh()->pricing_min)->toBe(100_000);

    $pricingLog = AuditLog::query()->where('action', 'designer.pricing_updated')->first();
    expect($pricingLog)->not->toBeNull();
    expect($pricingLog->metadata['before']['pricing_min'])->toBe(50_000);
    expect($pricingLog->metadata['after']['pricing_min'])->toBe(100_000);
    expect($pricingLog->metadata['before']['pricing_max'])->toBe(200_000);
    expect($pricingLog->metadata['after']['pricing_max'])->toBe(500_000);
});

// ── Edit specializations (QA-AD-DESIGNER-004) ─────────────────────

it('updates specializations via TagsInput action with diff in audit log', function (): void {
    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewDesignerProfile::class, ['record' => $this->profile->getKey()])
        ->callAction('edit_specializations', data: [
            'specializations' => ['Wedding Dress', 'Suit/Tuxedo'], // removed "Kaba & Slit", added "Suit/Tuxedo"
        ]);

    $fresh = $this->profile->fresh();
    expect($fresh->specializations)->toBe(['Wedding Dress', 'Suit/Tuxedo']);

    $log = AuditLog::query()->where('action', 'designer.specializations_updated')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['added'])->toBe(['Suit/Tuxedo']);
    expect($log->metadata['removed'])->toBe(['Kaba & Slit']);
});

// ── Hide portfolio image (QA-AD-DESIGNER-005) ─────────────────────

it('marks a portfolio image as hidden via JSONB flag with audit log', function (): void {
    $this->actingAs($this->support);

    Livewire\Livewire::test(ViewDesignerProfile::class, ['record' => $this->profile->getKey()])
        ->callAction('hide_portfolio_image', data: ['image_index' => 1]);

    $fresh = $this->profile->fresh();
    expect($fresh->portfolio_images[0]['is_hidden'] ?? false)->toBeFalse();
    expect($fresh->portfolio_images[1]['is_hidden'])->toBeTrue();
    expect($fresh->portfolio_images[2]['is_hidden'] ?? false)->toBeFalse();
    expect(count($fresh->portfolio_images))->toBe(3); // not removed, just flagged

    $log = AuditLog::query()->where('action', 'designer.portfolio_image_hidden')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['image_index'])->toBe(1);
    expect($log->metadata['image_url'])->toContain('2.jpg');
});

// ── Force-delete portfolio image (QA-AD-DESIGNER-005) ─────────────

it('removes a portfolio image and re-indexes order field', function (): void {
    $this->actingAs($this->admin); // super-admin required

    Livewire\Livewire::test(ViewDesignerProfile::class, ['record' => $this->profile->getKey()])
        ->callAction('force_delete_portfolio_image', data: ['image_index' => 0]);

    $fresh = $this->profile->fresh();
    expect(count($fresh->portfolio_images))->toBe(2);
    expect($fresh->portfolio_images[0]['caption'])->toBe('Kaba B'); // shifted up
    expect($fresh->portfolio_images[0]['order'])->toBe(0); // re-indexed
    expect($fresh->portfolio_images[1]['order'])->toBe(1);

    $log = AuditLog::query()->where('action', 'designer.portfolio_image_force_deleted')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['image_url'])->toContain('1.jpg');
});

it('denies force-delete to non-super-admin', function (): void {
    expect($this->support->can('forceDeletePortfolioImage', $this->profile))->toBeFalse();
    expect($this->admin->can('forceDeletePortfolioImage', $this->profile))->toBeTrue();
});

// ── Hard-delete with cascade (QA-AD-DESIGNER-007) ─────────────────

it('hard-deletes designer profile and cancels every active order via OrderService', function (): void {
    $client = User::factory()->client()->create();

    // Mix of active + terminal orders. Active should be cancelled; terminal
    // should be untouched.
    $activeOrder = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $this->designerUser->id,
        'status' => OrderStatus::Confirmed,
    ]);
    $deliveredOrder = Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $this->designerUser->id,
        'status' => OrderStatus::Delivered,
    ]);

    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewDesignerProfile::class, ['record' => $this->profile->getKey()])
        ->callAction('hard_delete', data: [
            'reason' => 'Designer absent for 90+ days; profile contains stale info.',
        ]);

    expect(DesignerProfile::query()->find($this->profile->id))->toBeNull();
    expect(DesignerProfile::withTrashed()->find($this->profile->id))->not->toBeNull();
    expect($activeOrder->fresh()->status)->toBe(OrderStatus::Cancelled);
    expect($deliveredOrder->fresh()->status)->toBe(OrderStatus::Delivered); // untouched

    // User account preserved (capability model)
    expect(User::query()->find($this->designerUser->id))->not->toBeNull();

    $log = AuditLog::query()->where('action', 'designer.hard_deleted')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['reason'])->toContain('absent');
    expect($log->metadata['orders_cancelled'])->toBe(1);
});

it('denies hard-delete to non-super-admin', function (): void {
    expect($this->support->can('hardDelete', $this->profile))->toBeFalse();
    expect($this->moderator->can('hardDelete', $this->profile))->toBeFalse();
    expect($this->admin->can('hardDelete', $this->profile))->toBeTrue();
});

// ── Restore (undo hard-delete) ────────────────────────────────────

it('restores a soft-deleted designer profile', function (): void {
    $this->profile->delete();
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ViewDesignerProfile::class, ['record' => $this->profile->getKey()])
        ->callAction('restore');

    expect($this->profile->fresh()->trashed())->toBeFalse();

    $log = AuditLog::query()->where('action', 'designer.restored')->first();
    expect($log)->not->toBeNull();
});

// ── Permission gates ─────────────────────────────────────────────

it('denies all moderation actions to read-only moderator role', function (): void {
    expect($this->moderator->can('toggleAccepting', $this->profile))->toBeFalse();
    expect($this->moderator->can('moderatePortfolio', $this->profile))->toBeFalse();
    expect($this->moderator->can('update', $this->profile))->toBeFalse();
    expect($this->moderator->can('view', $this->profile))->toBeTrue();
});

it('grants all designer abilities to super-admin via Gate::before', function (): void {
    expect($this->admin->can('toggleAccepting', $this->profile))->toBeTrue();
    expect($this->admin->can('moderatePortfolio', $this->profile))->toBeTrue();
    expect($this->admin->can('forceDeletePortfolioImage', $this->profile))->toBeTrue();
    expect($this->admin->can('hardDelete', $this->profile))->toBeTrue();
    expect($this->admin->can('restore', $this->profile))->toBeTrue();
});

// ── No bulk actions ──────────────────────────────────────────────

it('exposes no bulk actions on DesignerProfileResource', function (): void {
    expect(DesignerProfileResource::table(
        new \Filament\Tables\Table(\Mockery::mock(\Filament\Tables\Contracts\HasTable::class))
    )->getBulkActions())->toBe([]);
});

it('shows designer verification as a badge on the list', function (): void {
    $this->designerUser->update(['is_verified' => true]);
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListDesignerProfiles::class)
        ->assertTableColumnStateSet('user.is_verified', true, $this->profile)
        ->assertSee('Verified');
});
