<?php

declare(strict_types=1);

use App\Models\BlueprintOption;
use App\Models\FashionInterest;
use App\Models\User;
use Database\Seeders\BlueprintOptionSeeder;
use Database\Seeders\FashionInterestSeeder;
use Database\Seeders\InitialSuperAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    // Most seeders require AdminRoleSeeder to have run so the super-admin
    // role exists. RefreshDatabase wipes everything, so we explicitly seed
    // the role layer at the top of each test that needs it.
    $this->seed(\Database\Seeders\AdminRoleSeeder::class);
});

it('keeps the row count stable when BlueprintOption seeder runs twice', function (): void {
    $this->seed(BlueprintOptionSeeder::class);
    $firstRunCount = BlueprintOption::query()->count();

    $this->seed(BlueprintOptionSeeder::class);
    $secondRunCount = BlueprintOption::query()->count();

    expect($secondRunCount)->toBe($firstRunCount);
});

it('corrects drifted BlueprintOption rows on re-seed', function (): void {
    $this->seed(BlueprintOptionSeeder::class);

    // Simulate an admin or migration drifting the canonical label.
    $row = BlueprintOption::query()->where('category', 'item_type')->where('value', 'material')->firstOrFail();
    $originalLabel = $row->label;
    $row->forceFill(['label' => 'WRONG_LABEL'])->save();

    $this->seed(BlueprintOptionSeeder::class);

    expect($row->fresh()->label)->toBe($originalLabel);
});

it('keeps the row count stable when FashionInterest seeder runs twice', function (): void {
    $this->seed(FashionInterestSeeder::class);
    $firstRunCount = FashionInterest::query()->count();

    $this->seed(FashionInterestSeeder::class);
    $secondRunCount = FashionInterest::query()->count();

    expect($secondRunCount)->toBe($firstRunCount);
});

it('corrects drifted FashionInterest rows on re-seed', function (): void {
    $this->seed(FashionInterestSeeder::class);

    $row = FashionInterest::query()->where('name', 'Casual Wear')->firstOrFail();
    $originalCategory = $row->category;
    $row->forceFill(['category' => 'wrong_category'])->save();

    $this->seed(FashionInterestSeeder::class);

    expect($row->fresh()->category)->toBe($originalCategory);
});

it('promotes the configured email to super-admin on first run', function (): void {
    config()->set('admin.bootstrap.email', 'first@nidlo.test');
    config()->set('admin.bootstrap.password', 'first-password');
    config()->set('admin.bootstrap.reset_password', false);

    $this->seed(InitialSuperAdminSeeder::class);

    $user = User::query()->where('email', 'first@nidlo.test')->firstOrFail();
    expect($user->hasRole('super-admin'))->toBeTrue();
});

it('is a no-op when re-seeded with the same email and reset_password disabled', function (): void {
    config()->set('admin.bootstrap.email', 'first@nidlo.test');
    config()->set('admin.bootstrap.password', 'first-password');
    config()->set('admin.bootstrap.reset_password', false);

    $this->seed(InitialSuperAdminSeeder::class);
    $userBefore = User::query()->where('email', 'first@nidlo.test')->firstOrFail();
    $passwordBefore = $userBefore->password;

    $this->seed(InitialSuperAdminSeeder::class);

    $countWithEmail = User::query()->where('email', 'first@nidlo.test')->count();
    expect($countWithEmail)->toBe(1)
        ->and($userBefore->fresh()->password)->toBe($passwordBefore);
});

it('promotes a NEW configured email without demoting the existing super-admin', function (): void {
    // First bootstrap pass with one email.
    config()->set('admin.bootstrap.email', 'old@nidlo.test');
    config()->set('admin.bootstrap.password', 'old-password');
    $this->seed(InitialSuperAdminSeeder::class);

    // Operator updates env to the real admin email, re-seeds.
    config()->set('admin.bootstrap.email', 'new@nidlo.test');
    config()->set('admin.bootstrap.password', 'new-password');
    $this->seed(InitialSuperAdminSeeder::class);

    $old = User::query()->where('email', 'old@nidlo.test')->firstOrFail();
    $new = User::query()->where('email', 'new@nidlo.test')->firstOrFail();

    expect($old->hasRole('super-admin'))->toBeTrue()
        ->and($new->hasRole('super-admin'))->toBeTrue();
});

it('preserves an existing user password on re-seed when reset_password is false', function (): void {
    config()->set('admin.bootstrap.email', 'existing@nidlo.test');

    // User pre-exists with a hand-set password.
    $user = User::factory()->create([
        'email' => 'existing@nidlo.test',
        'password' => Hash::make('hand-set-password'),
    ]);

    config()->set('admin.bootstrap.password', 'seeder-password');
    config()->set('admin.bootstrap.reset_password', false);

    $this->seed(InitialSuperAdminSeeder::class);

    expect(Hash::check('hand-set-password', $user->fresh()->password))->toBeTrue()
        ->and($user->fresh()->hasRole('super-admin'))->toBeTrue();
});

it('rotates the password when reset_password is explicitly true', function (): void {
    config()->set('admin.bootstrap.email', 'rotate@nidlo.test');

    $user = User::factory()->create([
        'email' => 'rotate@nidlo.test',
        'password' => Hash::make('old-password'),
    ]);

    config()->set('admin.bootstrap.password', 'new-rotated-password');
    config()->set('admin.bootstrap.reset_password', true);

    $this->seed(InitialSuperAdminSeeder::class);

    expect(Hash::check('new-rotated-password', $user->fresh()->password))->toBeTrue()
        ->and(Hash::check('old-password', $user->fresh()->password))->toBeFalse();
});

it('refuses to run in production when the email is empty', function (): void {
    config()->set('admin.bootstrap.email', null);
    config()->set('admin.bootstrap.password', null);
    app()->detectEnvironment(fn () => 'production');

    // Call the seeder directly; $this->seed() goes through artisan's db:seed
    // command which prompts for "are you sure?" in production and trips the
    // OutputStyle mock before our RuntimeException ever fires.
    expect(fn () => (new InitialSuperAdminSeeder)->run())
        ->toThrow(\RuntimeException::class, 'INITIAL_ADMIN_EMAIL is required in production');
});
