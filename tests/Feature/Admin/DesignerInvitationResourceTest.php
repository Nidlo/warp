<?php

declare(strict_types=1);

use App\Filament\Resources\DesignerInvitationResource\Pages\ListDesignerInvitations;
use App\Models\DesignerInvitation;
use App\Models\User;
use Database\Seeders\AdminRoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(AdminRoleSeeder::class);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('lets a super-admin issue a designer invite', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');
    $this->actingAs($admin);

    Livewire::test(ListDesignerInvitations::class)
        ->callAction('issue', ['note' => 'Ama, Kumasi', 'expires_in_days' => 30])
        ->assertHasNoActionErrors();

    $invitation = DesignerInvitation::query()->sole();
    expect($invitation->note)->toBe('Ama, Kumasi')
        ->and($invitation->created_by)->toBe($admin->id)
        ->and($invitation->expires_at?->isFuture())->toBeTrue();
});

it('keeps support staff out of designer invites', function (): void {
    $support = User::factory()->create();
    $support->assignRole('support');
    $this->actingAs($support);

    Livewire::test(ListDesignerInvitations::class)->assertForbidden();
});

it('shows unused, used and expired invite status badges', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');
    $this->actingAs($admin);

    $unused = DesignerInvitation::issue($admin, 'unused', now()->addDays(7))['invitation'];
    $used = DesignerInvitation::issue($admin, 'used', now()->addDays(7))['invitation'];
    $used->update(['used_at' => now(), 'used_by' => User::factory()->create()->id]);
    $expired = DesignerInvitation::issue($admin, 'expired', now()->addDay())['invitation'];
    $expired->update(['expires_at' => now()->subDay()]);

    Livewire::test(ListDesignerInvitations::class)
        ->assertTableColumnStateSet('status', 'Unused', $unused)
        ->assertTableColumnStateSet('status', 'Used', $used)
        ->assertTableColumnStateSet('status', 'Expired', $expired);
});
