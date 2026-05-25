<?php

declare(strict_types=1);

use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\DesignerProfile;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Permission::firstOrCreate(['name' => 'user.view', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'finance', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'moderator', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    // Plain client - no designer profile, no admin role.
    $this->client = User::factory()->create();

    // Designer - has a designer_profile row.
    $this->designer = User::factory()->create();
    DesignerProfile::factory()->create(['user_id' => $this->designer->id]);

    // Another admin tier.
    $this->support = User::factory()->create();
    $this->support->assignRole('support');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('Clients tab shows only users without designer_profile + without admin role', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListUsers::class, ['activeTab' => 'clients'])
        ->assertCanSeeTableRecords([$this->client])
        ->assertCanNotSeeTableRecords([$this->designer, $this->support, $this->admin]);
});

it('Designers tab shows only users with designer_profile (admins-who-are-designers included)', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListUsers::class, ['activeTab' => 'designers'])
        ->assertCanSeeTableRecords([$this->designer])
        ->assertCanNotSeeTableRecords([$this->client, $this->support, $this->admin]);
});

it('Admins tab shows only users with at least one admin/staff role', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListUsers::class, ['activeTab' => 'admins'])
        ->assertCanSeeTableRecords([$this->admin, $this->support])
        ->assertCanNotSeeTableRecords([$this->client, $this->designer]);
});

it('All tab (default) shows everyone', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(ListUsers::class)
        ->assertCanSeeTableRecords([
            $this->admin,
            $this->client,
            $this->designer,
            $this->support,
        ]);
});
