<?php

declare(strict_types=1);

use App\Models\DesignerInvitation;
use App\Models\DesignerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Designer signup is invite-only: a one-time admin-issued code makes one
 * user a designer; nothing else does.
 */
function becomeDesignerMutation(): string
{
    return 'mutation ($code: String) { becomeDesigner(inviteCode: $code) { id isDesigner } }';
}

it('refuses to make a designer without a code', function (): void {
    $user = User::factory()->client()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => becomeDesignerMutation(),
    ]);

    expect($response->json('errors.0.extensions.validation.inviteCode'))->not->toBeNull()
        ->and($user->fresh()->isDesigner())->toBeFalse();
});

it('makes a designer with a valid code and uses the code up', function (): void {
    $user = User::factory()->client()->create();
    ['invitation' => $invitation, 'code' => $code] = DesignerInvitation::issue(null, 'Ama, Kumasi');

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => becomeDesignerMutation(),
        // People type codes in lower case and with spaces.
        'variables' => ['code' => ' '.strtolower(substr($code, 0, 6)).' '.strtolower(substr($code, 6)).' '],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.becomeDesigner.isDesigner'))->toBeTrue()
        ->and($invitation->fresh()->used_by)->toBe($user->id)
        ->and($invitation->fresh()->used_at)->not->toBeNull();
});

it('refuses a code that has already been used', function (): void {
    $code = DesignerInvitation::issue(null)['code'];
    $first = User::factory()->client()->create();
    $second = User::factory()->client()->create();

    $this->actingAs($first, 'sanctum')->postJson('/graphql', [
        'query' => becomeDesignerMutation(),
        'variables' => ['code' => $code],
    ])->assertJsonMissingPath('errors');

    $response = $this->actingAs($second, 'sanctum')->postJson('/graphql', [
        'query' => becomeDesignerMutation(),
        'variables' => ['code' => $code],
    ]);

    expect($response->json('errors.0.extensions.validation.inviteCode'))->not->toBeNull()
        ->and($second->fresh()->isDesigner())->toBeFalse();
});

it('refuses an expired code', function (): void {
    $code = DesignerInvitation::issue(null, null, now()->subDay())['code'];
    $user = User::factory()->client()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => becomeDesignerMutation(),
        'variables' => ['code' => $code],
    ]);

    expect($response->json('errors.0.extensions.validation.inviteCode'))->not->toBeNull();
});

it('leaves existing designers alone without a code', function (): void {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => becomeDesignerMutation(),
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.becomeDesigner.isDesigner'))->toBeTrue();
});

it('never stores the plain code', function (): void {
    ['invitation' => $invitation, 'code' => $code] = DesignerInvitation::issue(null);

    expect($invitation->fresh()->code_hash)->not->toBe($code)
        ->and(strlen($code))->toBe(12);
});
