<?php

declare(strict_types=1);

use App\Filament\Resources\ReviewResource;
use App\Filament\Resources\ReviewResource\Pages\ListReviews;
use App\Filament\Resources\ReviewResource\Pages\ViewReview;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Review;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['user.view', 'moderation.view', 'moderation.remove_content'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    $moderator = Role::firstOrCreate(['name' => 'moderator', 'guard_name' => 'web']);
    $moderator->syncPermissions(['user.view', 'moderation.view', 'moderation.remove_content']);
    $finance = Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);
    $finance->syncPermissions([]);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');
    $this->moderator = User::factory()->create();
    $this->moderator->assignRole('moderator');
    $this->finance = User::factory()->create();
    $this->finance->assignRole('finance');

    $this->client = User::factory()->client()->create();
    $this->designer = User::factory()->designer()->create();
    $order = Order::factory()->create([
        'client_id' => $this->client->id,
        'designer_id' => $this->designer->id,
    ]);
    $this->review = Review::factory()->create([
        'order_id' => $order->id,
        'reviewer_id' => $this->client->id,
        'designer_id' => $this->designer->id,
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('renders the review list for moderator', function (): void {
    $this->actingAs($this->moderator);

    Livewire\Livewire::test(ListReviews::class)
        ->assertCanSeeTableRecords([$this->review]);
});

it('hides a review via the action and audit-logs review.hidden', function (): void {
    $this->actingAs($this->moderator);

    Livewire\Livewire::test(ViewReview::class, ['record' => $this->review->getKey()])
        ->callAction('hide_review', data: [
            'reason' => 'Content violates community standards.',
        ]);

    expect($this->review->fresh()->hidden_at)->not->toBeNull();

    $log = AuditLog::query()->where('action', 'review.hidden')->first();
    expect($log)->not->toBeNull();
});

it('denies review view to finance role (no moderation.view)', function (): void {
    expect($this->finance->can('viewAny', Review::class))->toBeFalse();
    expect($this->moderator->can('viewAny', Review::class))->toBeTrue();
    expect($this->admin->can('viewAny', Review::class))->toBeTrue();
});

it('denies review hide to finance role', function (): void {
    expect($this->finance->can('hide', $this->review))->toBeFalse();
    expect($this->moderator->can('hide', $this->review))->toBeTrue();
    expect($this->admin->can('hide', $this->review))->toBeTrue();
});

it('exposes no bulk actions on ReviewResource', function (): void {
    expect(ReviewResource::table(
        new \Filament\Tables\Table(\Mockery::mock(\Filament\Tables\Contracts\HasTable::class))
    )->getBulkActions())->toBe([]);
});

it('shows hidden reviews with a hidden badge', function (): void {
    $this->review->update(['hidden_at' => now()]);
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListReviews::class)
        ->assertTableColumnStateSet('visibility', 'Hidden', $this->review);
});
