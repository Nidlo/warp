<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('joins first + last with a space', function () {
    $user = User::create(['phone' => '+233241000001', 'first_name' => 'Kofi', 'last_name' => 'Mensah']);
    expect($user->full_name)->toBe('Kofi Mensah');
});

it('weaves other_names between first and last (Ghanaian convention)', function () {
    $user = User::create([
        'phone' => '+233241000002',
        'first_name' => 'Kofi',
        'other_names' => 'Manu',
        'last_name' => 'Mensah',
    ]);
    expect($user->full_name)->toBe('Kofi Manu Mensah');
});

it('omits null parts cleanly (no double spaces)', function () {
    $user = User::create(['phone' => '+233241000003', 'first_name' => 'Kofi', 'last_name' => null]);
    expect($user->full_name)->toBe('Kofi');

    $user2 = User::create(['phone' => '+233241000004', 'last_name' => 'Mensah']);
    expect($user2->full_name)->toBe('Mensah');
});

it('trims whitespace from each part (form input may have padding)', function () {
    $user = User::create([
        'phone' => '+233241000005',
        'first_name' => '  Kofi  ',
        'last_name' => '  Mensah  ',
    ]);
    expect($user->full_name)->toBe('Kofi Mensah');
});

it('treats whitespace-only parts as missing', function () {
    $user = User::create([
        'phone' => '+233241000006',
        'first_name' => 'Kofi',
        'other_names' => '   ',
        'last_name' => 'Mensah',
    ]);
    expect($user->full_name)->toBe('Kofi Mensah');
});

it('returns null when every part is empty', function () {
    $user = User::create(['phone' => '+233241000007']);
    expect($user->full_name)->toBeNull();

    $user2 = User::create([
        'phone' => '+233241000008',
        'first_name' => '   ',
        'last_name' => null,
    ]);
    expect($user2->full_name)->toBeNull();
});
