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
        'variables' => ['query' => 'akua.owusu@ex'],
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
        'variables' => ['query' => 'stranger@ex'],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.searchClients'))->toBeEmpty();
});
