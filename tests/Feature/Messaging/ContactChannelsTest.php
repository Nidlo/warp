<?php

declare(strict_types=1);

use App\Models\ContactChannel;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

const CHANNELS_QUERY = '{ contactChannels { id app displayHandle verifiedAt isPrimary } }';

it('lists the caller\'s chat apps with masked handles', function () {
    $user = User::factory()->create();
    ContactChannel::factory()->for($user)->create([
        'identifier' => '555123456',
        'metadata' => ['username' => 'amaowusu'],
        'is_primary' => true,
    ]);
    ContactChannel::factory()->whatsapp()->for($user)->create(['identifier' => '+233241234567']);
    ContactChannel::factory()->create();

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', ['query' => CHANNELS_QUERY])
        ->assertJsonMissingPath('errors')
        ->assertJsonCount(2, 'data.contactChannels')
        ->assertJsonStructure(['data' => ['contactChannels' => [['id', 'app', 'displayHandle', 'verifiedAt', 'isPrimary']]]])
        ->assertJsonPath('data.contactChannels.0.app', 'TELEGRAM')
        ->assertJsonPath('data.contactChannels.0.displayHandle', '@am******')
        ->assertJsonPath('data.contactChannels.1.app', 'WHATSAPP')
        ->assertJsonPath('data.contactChannels.1.displayHandle', '+233 ** *** 67');

    expect($response->getContent())->not->toContain('555123456')->not->toContain('241234567');
});

it('disconnects only the caller\'s own channel', function () {
    $user = User::factory()->create();
    $mine = ContactChannel::factory()->for($user)->create();
    $theirs = ContactChannel::factory()->create();

    $mutation = 'mutation ($id: ID!) { disconnectContactChannel(id: $id) }';

    $this->actingAs($user, 'sanctum')->postJson('/graphql', ['query' => $mutation, 'variables' => ['id' => $theirs->id]])
        ->assertJsonPath('errors.0.message', fn ($m) => is_string($m));
    expect(ContactChannel::query()->whereKey($theirs->id)->exists())->toBeTrue();

    $this->actingAs($user, 'sanctum')->postJson('/graphql', ['query' => $mutation, 'variables' => ['id' => $mine->id]])
        ->assertJsonPath('data.disconnectContactChannel', true);
    expect(ContactChannel::query()->whereKey($mine->id)->exists())->toBeFalse();
});

it('keeps exactly one primary channel', function () {
    $user = User::factory()->create();
    $telegram = ContactChannel::factory()->for($user)->create(['is_primary' => true]);
    $whatsapp = ContactChannel::factory()->whatsapp()->for($user)->create();

    $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($id: ID!) { makePrimaryContactChannel(id: $id) { id isPrimary } }',
        'variables' => ['id' => $whatsapp->id],
    ])->assertJsonPath('data.makePrimaryContactChannel.isPrimary', true);

    expect($telegram->refresh()->is_primary)->toBeFalse()
        ->and($whatsapp->refresh()->is_primary)->toBeTrue();
});

it('refuses to make an unverified channel primary', function () {
    $user = User::factory()->create();
    $pending = ContactChannel::factory()->for($user)->create(['verified_at' => null]);

    $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'mutation ($id: ID!) { makePrimaryContactChannel(id: $id) { id } }',
        'variables' => ['id' => $pending->id],
    ])->assertJsonPath('errors.0.extensions.validation.id.0', 'Finish connecting this app before making it your main one.');
});

it('lets one chat belong to one account only', function () {
    ContactChannel::factory()->create(['identifier' => '777']);

    expect(fn () => ContactChannel::factory()->create(['identifier' => '777']))->toThrow(QueryException::class);
});

it('needs a signed-in user', function () {
    $this->postJson('/graphql', ['query' => CHANNELS_QUERY])
        ->assertJsonPath('errors.0.message', 'Unauthenticated.');
});

it('stores chat metadata encrypted', function () {
    $channel = ContactChannel::factory()->create(['metadata' => ['username' => 'secretname']]);

    $raw = DB::table('contact_channels')->where('id', $channel->id)->value('metadata');
    expect($raw)->not->toContain('secretname');
});
