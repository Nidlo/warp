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
