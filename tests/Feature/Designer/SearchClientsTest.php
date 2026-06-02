<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

const SEARCH_QUERY = '
    query ($query: String!) {
        searchClients(query: $query) {
            id
            kind
            fullName
        }
    }
';

it('returns only clients who have an order with the searching designer', function (): void {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $myClient = User::factory()->create(['first_name' => 'Ama', 'last_name' => 'Asante', 'phone' => '+233201111111']);
    $strangerClient = User::factory()->create(['first_name' => 'Kofi', 'last_name' => 'Mensah', 'phone' => '+233202222222']);

    // Only myClient has an order with this designer
    Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $myClient->id,
        'status' => OrderStatus::Pending,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => SEARCH_QUERY,
        'variables' => ['query' => 'ma'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $ids = collect($response->json('data.searchClients'))->pluck('id');

    expect($ids)->toContain($myClient->id);
    expect($ids)->not->toContain($strangerClient->id);
});

it('returns empty result for queries shorter than 2 characters', function (): void {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => SEARCH_QUERY,
        'variables' => ['query' => 'A'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.searchClients'))->toBeEmpty();
});

it('rejects non-designer users', function (): void {
    $client = User::factory()->client()->create();

    $response = $this->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => SEARCH_QUERY,
        'variables' => ['query' => 'Ama'],
    ]);

    $response->assertOk();
    expect($response->json('errors'))->not->toBeEmpty();
});

it('does not return the designer themselves in search results', function (): void {
    $designer = User::factory()->designer()->create(['first_name' => 'Ama']);
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => SEARCH_QUERY,
        'variables' => ['query' => 'Ama'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $ids = collect($response->json('data.searchClients'))->pluck('id');

    expect($ids)->not->toContain($designer->id);
});

it('does not expose clients who ordered from a different designer', function (): void {
    $designer1 = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer1->id]);

    $designer2 = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer2->id]);

    $sharedClient = User::factory()->create(['first_name' => 'Yaw', 'last_name' => 'Boateng']);

    // Client only ordered from designer2
    Order::factory()->create([
        'designer_id' => $designer2->id,
        'client_id' => $sharedClient->id,
        'status' => OrderStatus::Pending,
    ]);

    // designer1 searches - should NOT see this client
    $response = $this->actingAs($designer1, 'sanctum')->postJson('/graphql', [
        'query' => SEARCH_QUERY,
        'variables' => ['query' => 'Yaw'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $ids = collect($response->json('data.searchClients'))->pluck('id');

    expect($ids)->not->toContain($sharedClient->id);
});

it('matches a client by email (within the designer-scoped set)', function (): void {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    $myClient = User::factory()->create([
        'first_name' => 'Akua',
        'last_name' => 'Owusu',
        'email' => 'akua.owusu@example.com',
    ]);
    Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => $myClient->id,
        'status' => OrderStatus::Pending,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($query: String!) {
                searchClients(query: $query) { id email }
            }
        ',
        // After Inc 1D, email substring search is gone; the FE pastes a
        // full email, which exact-matches via the email_hash column.
        'variables' => ['query' => 'akua.owusu@example.com'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $rows = collect($response->json('data.searchClients'));
    expect($rows->pluck('id'))->toContain($myClient->id);
    expect($rows->firstWhere('id', $myClient->id)['email'])
        ->toBe('akua.owusu@example.com');
});

it('does NOT match a strangers email (designer scope still enforced)', function (): void {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    // No order with this designer -> must stay invisible even by email.
    User::factory()->create([
        'first_name' => 'Stranger',
        'email' => 'stranger@example.com',
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => SEARCH_QUERY,
        // Exact-match-only since Inc 1D. Even a full email should not
        // match a stranger because the designer scope is still applied.
        'variables' => ['query' => 'stranger@example.com'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.searchClients'))->toBeEmpty();
});

// --- Walk-in surfacing (the gap behind "I can't find my client") ---

const WALKIN_DETAIL_QUERY = '
    query ($query: String!) {
        searchClients(query: $query) {
            id
            kind
            fullName
            phone
            email
            pendingPhone
            pendingEmail
        }
    }
';

it('surfaces this designer\'s own walk-in orders in the search', function (): void {
    // The reported bug: designer creates an External order for "Ama" with
    // just a phone, then later searches "Ama" and finds nothing because
    // the resolver only looked at orders with client_id set. Walk-ins
    // should now show up as kind="walkin" rows.
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => null,
        'client_name' => 'Ama Walk-In',
        'client_phone' => '+233241234567',
        'client_email' => null,
        'status' => OrderStatus::Pending,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => WALKIN_DETAIL_QUERY,
        'variables' => ['query' => 'Ama'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $rows = collect($response->json('data.searchClients'));
    $walkin = $rows->firstWhere('kind', 'walkin');

    expect($walkin)->not->toBeNull();
    expect($walkin['id'])->toBeNull();
    expect($walkin['fullName'])->toBe('Ama Walk-In');
    expect($walkin['pendingPhone'])->toBe('+233241234567');
});

it('finds a walk-in by email when the designer only had an email', function (): void {
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    Order::factory()->create([
        'designer_id' => $designer->id,
        'client_id' => null,
        'client_name' => 'Email Only',
        'client_phone' => null,
        'client_email' => 'emailonly@example.com',
        'status' => OrderStatus::Pending,
    ]);

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => WALKIN_DETAIL_QUERY,
        'variables' => ['query' => 'emailonly'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $rows = collect($response->json('data.searchClients'));
    $walkin = $rows->firstWhere('kind', 'walkin');

    expect($walkin)->not->toBeNull();
    expect($walkin['pendingEmail'])->toBe('emailonly@example.com');
});

it('does NOT surface another designer\'s walk-ins (BE-C9 scope holds)', function (): void {
    $myDesigner = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $myDesigner->id]);

    $otherDesigner = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $otherDesigner->id]);

    // The OTHER designer's walk-in. Must remain invisible to myDesigner.
    Order::factory()->create([
        'designer_id' => $otherDesigner->id,
        'client_id' => null,
        'client_name' => 'Yaa Other',
        'client_phone' => '+233200000000',
        'status' => OrderStatus::Pending,
    ]);

    $response = $this->actingAs($myDesigner, 'sanctum')->postJson('/graphql', [
        'query' => SEARCH_QUERY,
        'variables' => ['query' => 'Yaa'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.searchClients'))->toBeEmpty();
});

it('collapses repeat walk-ins on the same handle into one row', function (): void {
    // Designer created three orders for the same External phone. The
    // search should return ONE row for that walk-in, not three.
    $designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $designer->id]);

    foreach (range(1, 3) as $i) {
        Order::factory()->create([
            'designer_id' => $designer->id,
            'client_id' => null,
            'client_name' => 'Repeat Customer',
            'client_phone' => '+233244555666',
            'status' => OrderStatus::Pending,
        ]);
    }

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => WALKIN_DETAIL_QUERY,
        'variables' => ['query' => 'Repeat'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $walkins = collect($response->json('data.searchClients'))->where('kind', 'walkin');
    expect($walkins)->toHaveCount(1);
});
