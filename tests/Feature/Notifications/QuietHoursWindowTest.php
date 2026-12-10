<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

/**
 * `User::isInQuietHours()` must agree byte-for-byte with the FE
 * `isInQuietHours` helper (frontend/src/lib/utils/quiet-hours.ts) - both
 * implementations are interpreted as UTC and use string comparison on
 * zero-padded HH:MM. (BE-NIDLO-PUSH-06)
 */
function userWithQuietHours(?string $start, ?string $end): User
{
    return User::create([
        'phone' => '+233241'.random_int(100000, 999999),
        'is_verified' => true,
        'quiet_hours_start' => $start,
        'quiet_hours_end' => $end,
    ]);
}

function freezeUtc(int $hour, int $min = 0): void
{
    Carbon::setTestNow(Carbon::createFromTimeString("{$hour}:{$min}", 'UTC'));
}

afterEach(function () {
    Carbon::setTestNow();
});

it('returns false when start is null', function () {
    $u = userWithQuietHours(null, '07:00');
    freezeUtc(23);
    expect($u->isInQuietHours())->toBeFalse();
});

it('returns false when end is null', function () {
    $u = userWithQuietHours('22:00', null);
    freezeUtc(23);
    expect($u->isInQuietHours())->toBeFalse();
});

it('returns false when both bounds are null', function () {
    $u = userWithQuietHours(null, null);
    freezeUtc(3);
    expect($u->isInQuietHours())->toBeFalse();
});

// ── same-day window ────────────────────────────────────────────────

it('same-day: in window at 12:00 (window 09:00-17:00)', function () {
    $u = userWithQuietHours('09:00', '17:00');
    freezeUtc(12);
    expect($u->isInQuietHours())->toBeTrue();
});

it('same-day: at start boundary inclusive', function () {
    $u = userWithQuietHours('09:00', '17:00');
    freezeUtc(9, 0);
    expect($u->isInQuietHours())->toBeTrue();
});

it('same-day: at end boundary exclusive', function () {
    $u = userWithQuietHours('09:00', '17:00');
    freezeUtc(17, 0);
    expect($u->isInQuietHours())->toBeFalse();
});

it('same-day: NOT before window', function () {
    $u = userWithQuietHours('09:00', '17:00');
    freezeUtc(8, 59);
    expect($u->isInQuietHours())->toBeFalse();
});

// ── overnight window ───────────────────────────────────────────────

it('overnight: in at 23:00 (window 22:00→07:00)', function () {
    $u = userWithQuietHours('22:00', '07:00');
    freezeUtc(23);
    expect($u->isInQuietHours())->toBeTrue();
});

it('overnight: in at 03:00 (pre-end)', function () {
    $u = userWithQuietHours('22:00', '07:00');
    freezeUtc(3);
    expect($u->isInQuietHours())->toBeTrue();
});

it('overnight: at start boundary inclusive', function () {
    $u = userWithQuietHours('22:00', '07:00');
    freezeUtc(22, 0);
    expect($u->isInQuietHours())->toBeTrue();
});

it('overnight: at end boundary exclusive', function () {
    $u = userWithQuietHours('22:00', '07:00');
    freezeUtc(7, 0);
    expect($u->isInQuietHours())->toBeFalse();
});

it('overnight: NOT during the daytime gap', function () {
    $u = userWithQuietHours('22:00', '07:00');
    freezeUtc(12);
    expect($u->isInQuietHours())->toBeFalse();
});

it('handles minute-level precision', function () {
    $u = userWithQuietHours('22:30', '07:00');

    freezeUtc(22, 29);
    expect($u->isInQuietHours())->toBeFalse();

    freezeUtc(22, 30);
    expect($u->isInQuietHours())->toBeTrue();
});
