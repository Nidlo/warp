<?php

declare(strict_types=1);

use App\Filament\Pages\System\MessagingSettingsPage;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'support', 'guard_name' => 'web']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->support = User::factory()->create();
    $this->support->assignRole('support');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('grants access to super-admin and denies support', function (): void {
    $this->actingAs($this->admin);
    expect(MessagingSettingsPage::canAccess())->toBeTrue();

    $this->actingAs($this->support);
    expect(MessagingSettingsPage::canAccess())->toBeFalse();
});

it('renders the email and retention sections with the save button', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(MessagingSettingsPage::class)
        ->assertSuccessful()
        ->assertSee('Values saved here override the RESEND_API_KEY')
        ->assertSee('Email provider (Resend)')
        ->assertSee('Message log retention')
        ->assertSee('Save settings');
});

it('shows the required error when the retention window is cleared', function (): void {
    $this->actingAs($this->admin);

    Livewire\Livewire::test(MessagingSettingsPage::class)
        ->fillForm(['retention_days' => null])
        ->call('save')
        ->assertHasFormErrors(['retention_days' => 'required']);
});
