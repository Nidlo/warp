<?php

declare(strict_types=1);

use App\Jobs\MergeSpecializationsJob;
use App\Models\AuditLog;
use App\Models\DesignerProfile;
use App\Models\Specialization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('rewrites designer_profiles.specializations and deletes the loser', function (): void {
    $admin = User::factory()->create();

    $winner = Specialization::query()->create([
        'name' => 'Wedding Dress',
        'slug' => 'wedding-dress',
        'is_default' => true,
        'is_quick_filter' => false,
        'is_pending' => false,
    ]);
    $loser = Specialization::query()->create([
        'name' => 'Wedding Gown',
        'slug' => 'wedding-gown',
        'is_default' => false,
        'is_quick_filter' => false,
        'is_pending' => false,
    ]);

    // 3 sample profiles:
    //  A — only loser
    //  B — both winner + loser (dedup expected)
    //  C — neither (unchanged)
    $userA = User::factory()->designer()->create();
    $userB = User::factory()->designer()->create();
    $userC = User::factory()->designer()->create();

    $profileA = DesignerProfile::factory()->create([
        'user_id' => $userA->id,
        'specializations' => ['Wedding Gown', 'Kaba & Slit'],
    ]);
    $profileB = DesignerProfile::factory()->create([
        'user_id' => $userB->id,
        'specializations' => ['Wedding Dress', 'Wedding Gown'],
    ]);
    $profileC = DesignerProfile::factory()->create([
        'user_id' => $userC->id,
        'specializations' => ['Suit/Tuxedo'],
    ]);

    $job = new MergeSpecializationsJob($winner->id, $loser->id, $admin->id);
    $job->handle();

    expect($profileA->fresh()->specializations)->toBe(['Wedding Dress', 'Kaba & Slit']);
    expect($profileB->fresh()->specializations)->toBe(['Wedding Dress']); // deduped
    expect($profileC->fresh()->specializations)->toBe(['Suit/Tuxedo']); // untouched

    expect(Specialization::query()->find($loser->id))->toBeNull();

    $log = AuditLog::query()->where('action', 'specialization.merged')->first();
    expect($log)->not->toBeNull();
    expect($log->metadata['profiles_updated'])->toBe(2);
    expect($log->metadata['winner']['name'])->toBe('Wedding Dress');
    expect($log->metadata['loser']['name'])->toBe('Wedding Gown');
});

it('is idempotent — re-running with a deleted loser is a silent no-op', function (): void {
    $admin = User::factory()->create();
    $winner = Specialization::query()->create([
        'name' => 'Suit', 'slug' => 'suit', 'is_default' => true, 'is_quick_filter' => false, 'is_pending' => false,
    ]);

    $job = new MergeSpecializationsJob($winner->id, '019df999-0000-7000-0000-000000000000', $admin->id);
    $job->handle(); // missing loser — early return

    // No audit log written for a no-op
    expect(AuditLog::query()->where('action', 'specialization.merged')->count())->toBe(0);
});

it('refuses to merge a specialization with itself', function (): void {
    $admin = User::factory()->create();
    $spec = Specialization::query()->create([
        'name' => 'Same', 'slug' => 'same', 'is_default' => false, 'is_quick_filter' => false, 'is_pending' => false,
    ]);

    $job = new MergeSpecializationsJob($spec->id, $spec->id, $admin->id);
    $job->handle();

    expect(Specialization::query()->find($spec->id))->not->toBeNull();
    expect(AuditLog::query()->where('action', 'specialization.merged')->count())->toBe(0);
});
