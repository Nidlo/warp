<?php

declare(strict_types=1);

use App\Models\DesignerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('calculates 0% for empty profile', function () {
    $user = User::factory()->designer()->create(['avatar_url' => null, 'city' => null]);
    $profile = DesignerProfile::factory()->create([
        'user_id' => $user->id,
        'bio' => null,
        'specializations' => null,
        'pricing_min' => null,
        'pricing_max' => null,
        'portfolio_images' => null,
        'profile_completeness' => 0,
    ]);

    expect($profile->calculateCompleteness())->toBe(0);
});

it('adds 10 points for avatar', function () {
    $user = User::factory()->designer()->create(['avatar_url' => 'https://example.com/avatar.jpg', 'city' => null]);
    $profile = DesignerProfile::factory()->create([
        'user_id' => $user->id,
        'bio' => null,
        'specializations' => null,
        'pricing_min' => null,
        'pricing_max' => null,
        'portfolio_images' => null,
    ]);

    expect($profile->calculateCompleteness())->toBe(10);
});

it('adds 15 points for bio', function () {
    $user = User::factory()->designer()->create(['avatar_url' => null, 'city' => null]);
    $profile = DesignerProfile::factory()->create([
        'user_id' => $user->id,
        'bio' => 'I specialize in traditional Ghanaian clothing.',
        'specializations' => null,
        'pricing_min' => null,
        'pricing_max' => null,
        'portfolio_images' => null,
    ]);

    expect($profile->calculateCompleteness())->toBe(15);
});

it('adds 25 points for 3+ portfolio images', function () {
    $user = User::factory()->designer()->create(['avatar_url' => null, 'city' => null]);
    $profile = DesignerProfile::factory()->create([
        'user_id' => $user->id,
        'bio' => null,
        'specializations' => null,
        'pricing_min' => null,
        'pricing_max' => null,
        'portfolio_images' => [
            ['url' => 'a.jpg', 'thumbnail_url' => 'at.jpg', 'order' => 0],
            ['url' => 'b.jpg', 'thumbnail_url' => 'bt.jpg', 'order' => 1],
            ['url' => 'c.jpg', 'thumbnail_url' => 'ct.jpg', 'order' => 2],
        ],
    ]);

    expect($profile->calculateCompleteness())->toBe(25);
});

it('gives 0 portfolio points for fewer than 3 images', function () {
    $user = User::factory()->designer()->create(['avatar_url' => null, 'city' => null]);
    $profile = DesignerProfile::factory()->create([
        'user_id' => $user->id,
        'bio' => null,
        'specializations' => null,
        'pricing_min' => null,
        'pricing_max' => null,
        'portfolio_images' => [
            ['url' => 'a.jpg', 'thumbnail_url' => 'at.jpg', 'order' => 0],
            ['url' => 'b.jpg', 'thumbnail_url' => 'bt.jpg', 'order' => 1],
        ],
    ]);

    expect($profile->calculateCompleteness())->toBe(0);
});

it('adds 15 points for specializations', function () {
    $user = User::factory()->designer()->create(['avatar_url' => null, 'city' => null]);
    $profile = DesignerProfile::factory()->create([
        'user_id' => $user->id,
        'bio' => null,
        'specializations' => ['kaba-and-slit', 'wedding-dress'],
        'pricing_min' => null,
        'pricing_max' => null,
        'portfolio_images' => null,
    ]);

    expect($profile->calculateCompleteness())->toBe(15);
});

it('adds 15 points for pricing range', function () {
    $user = User::factory()->designer()->create(['avatar_url' => null, 'city' => null]);
    $profile = DesignerProfile::factory()->create([
        'user_id' => $user->id,
        'bio' => null,
        'specializations' => null,
        'pricing_min' => 5000,
        'pricing_max' => 30000,
        'portfolio_images' => null,
    ]);

    expect($profile->calculateCompleteness())->toBe(15);
});

it('adds 10 points for city', function () {
    $user = User::factory()->designer()->create(['avatar_url' => null, 'city' => 'Accra']);
    $profile = DesignerProfile::factory()->create([
        'user_id' => $user->id,
        'bio' => null,
        'specializations' => null,
        'pricing_min' => null,
        'pricing_max' => null,
        'portfolio_images' => null,
    ]);

    expect($profile->calculateCompleteness())->toBe(10);
});

it('calculates maximum score for a fully complete profile', function () {
    $user = User::factory()->designer()->create([
        'avatar_url' => 'https://example.com/avatar.jpg',
        'city' => 'Accra',
    ]);
    $profile = DesignerProfile::factory()->create([
        'user_id' => $user->id,
        'bio' => 'Expert designer in Ghana.',
        'specializations' => ['kaba-and-slit'],
        'pricing_min' => 5000,
        'pricing_max' => 30000,
        'portfolio_images' => [
            ['url' => 'a.jpg', 'thumbnail_url' => 'at.jpg', 'order' => 0],
            ['url' => 'b.jpg', 'thumbnail_url' => 'bt.jpg', 'order' => 1],
            ['url' => 'c.jpg', 'thumbnail_url' => 'ct.jpg', 'order' => 2],
        ],
    ]);
    // Completeness now sources orders from the live orders table (the
    // legacy denorm column was never updated). Seed a real delivered
    // order so the +10 bonus actually fires.
    \App\Models\Order::factory()->create([
        'designer_id' => $user->id,
        'client_id' => \App\Models\User::factory()->client()->create()->id,
        'status' => \App\Enums\OrderStatus::Delivered->value,
    ]);

    // avatar(10) + bio(15) + portfolio(25) + specializations(15) + pricing(15) + city(10) + orders(10) = 100
    expect($profile->calculateCompleteness())->toBe(100);
});

it('computeCompletenessChecklist returns all false for an empty profile', function () {
    $user = User::factory()->designer()->create(['avatar_url' => null, 'city' => null]);
    $profile = DesignerProfile::factory()->create([
        'user_id' => $user->id,
        'bio' => null,
        'specializations' => null,
        'pricing_min' => null,
        'pricing_max' => null,
        'portfolio_images' => null,
    ]);

    expect($profile->computeCompletenessChecklist())->toBe([
        'avatar' => false,
        'bio' => false,
        'portfolio' => false,
        'specializations' => false,
        'pricing' => false,
        'city' => false,
        'ordersCompleted' => false,
    ]);
});

it('computeCompletenessChecklist returns true only for items the designer has done', function () {
    $user = User::factory()->designer()->create([
        'avatar_url' => 'https://example.com/avatar.jpg',
        'city' => null,
    ]);
    $profile = DesignerProfile::factory()->create([
        'user_id' => $user->id,
        'bio' => 'Hi.',
        'specializations' => null,
        'pricing_min' => 5000,
        'pricing_max' => 30000,
        'portfolio_images' => [
            ['url' => 'a.jpg', 'thumbnail_url' => 'a.jpg', 'order' => 0],
            ['url' => 'b.jpg', 'thumbnail_url' => 'b.jpg', 'order' => 1],
        ],
    ]);

    $checklist = $profile->computeCompletenessChecklist();

    expect($checklist['avatar'])->toBeTrue();
    expect($checklist['bio'])->toBeTrue();
    expect($checklist['pricing'])->toBeTrue();
    expect($checklist['portfolio'])->toBeFalse();
    expect($checklist['specializations'])->toBeFalse();
    expect($checklist['city'])->toBeFalse();
    expect($checklist['ordersCompleted'])->toBeFalse();
});

it('checklist booleans line up with calculateCompleteness when everything is done', function () {
    $user = User::factory()->designer()->create([
        'avatar_url' => 'https://example.com/avatar.jpg',
        'city' => 'Accra',
    ]);
    $profile = DesignerProfile::factory()->create([
        'user_id' => $user->id,
        'bio' => 'Bio.',
        'specializations' => ['kaba-and-slit'],
        'pricing_min' => 5000,
        'pricing_max' => 30000,
        'portfolio_images' => [
            ['url' => 'a.jpg', 'thumbnail_url' => 'a.jpg', 'order' => 0],
            ['url' => 'b.jpg', 'thumbnail_url' => 'b.jpg', 'order' => 1],
            ['url' => 'c.jpg', 'thumbnail_url' => 'c.jpg', 'order' => 2],
        ],
    ]);
    \App\Models\Order::factory()->create([
        'designer_id' => $user->id,
        'client_id' => User::factory()->client()->create()->id,
        'status' => \App\Enums\OrderStatus::Delivered->value,
    ]);

    foreach ($profile->computeCompletenessChecklist() as $value) {
        expect($value)->toBeTrue();
    }
    expect($profile->calculateCompleteness())->toBe(100);
});

it('persists completeness via recalculateCompleteness', function () {
    $user = User::factory()->designer()->create([
        'avatar_url' => 'https://example.com/avatar.jpg',
        'city' => 'Accra',
    ]);
    $profile = DesignerProfile::factory()->create([
        'user_id' => $user->id,
        'bio' => 'Bio here.',
        'specializations' => ['kaba-and-slit'],
        'pricing_min' => null,
        'pricing_max' => null,
        'portfolio_images' => null,
        'profile_completeness' => 0,
    ]);

    $score = $profile->recalculateCompleteness();

    // avatar(10) + bio(15) + specializations(15) + city(10) = 50
    expect($score)->toBe(50);
    expect($profile->refresh()->profile_completeness)->toBe(50);
});
