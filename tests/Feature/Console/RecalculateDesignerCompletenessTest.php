<?php

declare(strict_types=1);

use App\Models\DesignerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('recalculates and persists completeness for all profiles', function (): void {
    // Profile whose stored score is stale (0) but now scores above 0
    $user = User::factory()->designer()->create(['city' => 'Accra']);
    $profile = DesignerProfile::factory()->create([
        'user_id' => $user->id,
        'bio' => 'Specialist in kente cloth.',
        'specializations' => ['kaba-and-slit'],
        'pricing_min' => 10000,
        'pricing_max' => 50000,
        'profile_completeness' => 0,
    ]);

    $this->artisan('designer:recalculate-completeness')->assertSuccessful();

    $profile->refresh();
    expect($profile->profile_completeness)->toBeGreaterThan(0);
});

it('leaves an already-correct score unchanged', function (): void {
    // No city on user, no avatar, no orders: bio(15)+portfolio(25)+specs(15)+pricing(15)=70 exactly
    $user = User::factory()->designer()->create(['city' => null, 'avatar_url' => null]);
    $profile = DesignerProfile::factory()->complete()->create([
        'user_id' => $user->id,
        'profile_completeness' => 70,
        'orders_completed' => 0,
    ]);

    $this->artisan('designer:recalculate-completeness')->assertSuccessful();

    expect($profile->refresh()->profile_completeness)->toBe(70);
});

it('dry run shows scores without persisting', function (): void {
    $user = User::factory()->designer()->create(['city' => 'Kumasi']);
    $profile = DesignerProfile::factory()->create([
        'user_id' => $user->id,
        'bio' => 'Wedding specialist.',
        'specializations' => ['wedding-dress'],
        'pricing_min' => 20000,
        'pricing_max' => 80000,
        'profile_completeness' => 0,
    ]);

    $this->artisan('designer:recalculate-completeness', ['--dry-run' => true])
        ->assertSuccessful();

    // Dry run must not persist
    expect($profile->refresh()->profile_completeness)->toBe(0);
});

it('reports success when no profiles exist', function (): void {
    $this->artisan('designer:recalculate-completeness')->assertSuccessful();
});
