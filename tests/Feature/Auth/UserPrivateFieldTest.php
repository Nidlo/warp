<?php

declare(strict_types=1);

use App\Models\DesignerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function designerGqlQuery(): string
{
    return '
        query ($slug: String!) {
            designer(slug: $slug) {
                id
                phone
                email
                locationLat
                locationLng
                region
                addressLine
                postalCode
                formattedAddress
                designerProfile { id }
            }
        }
    ';
}

function createTestDesigner(): array
{
    $user = User::factory()->create([
        'phone' => '+233241111111',
        'email' => 'secret@example.com',
        'location_lat' => 5.6037,
        'location_lng' => -0.1870,
        'region' => 'Greater Accra',
        'address_line' => '12 Independence Ave',
        'postal_code' => 'GA-123-4567',
        'formatted_address' => '12 Independence Ave, Accra, Ghana',
    ]);
    $profile = DesignerProfile::factory()->create(['user_id' => $user->id]);

    return [$user, $profile];
}

// ── Unauthenticated visitor ─────────────────────────────────────────────────

it('hides phone, email and location from unauthenticated visitors', function (): void {
    [$user, $profile] = createTestDesigner();

    $response = $this->postJson('/graphql', [
        'query' => designerGqlQuery(),
        'variables' => ['slug' => $profile->slug],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.designer');

    expect($data['phone'])->toBeNull();
    expect($data['email'])->toBeNull();
    expect($data['locationLat'])->toBeNull();
    expect($data['locationLng'])->toBeNull();
    expect($data['addressLine'])->toBeNull();
    expect($data['postalCode'])->toBeNull();
    expect($data['formattedAddress'])->toBeNull();
    // region is coarse (like city) and intentionally public.
    expect($data['region'])->toBe('Greater Accra');
});

// ── Different authenticated user ────────────────────────────────────────────

it('hides phone, email and location from a different authenticated user', function (): void {
    [$designer, $profile] = createTestDesigner();
    $other = User::factory()->create();

    $response = $this->actingAs($other, 'sanctum')->postJson('/graphql', [
        'query' => designerGqlQuery(),
        'variables' => ['slug' => $profile->slug],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.designer');

    expect($data['phone'])->toBeNull();
    expect($data['email'])->toBeNull();
    expect($data['locationLat'])->toBeNull();
    expect($data['locationLng'])->toBeNull();
    expect($data['addressLine'])->toBeNull();
    expect($data['postalCode'])->toBeNull();
    expect($data['formattedAddress'])->toBeNull();
    expect($data['region'])->toBe('Greater Accra');
});

// ── Owner queries their own profile ────────────────────────────────────────

it('exposes own phone, email and location when the designer views their own profile', function (): void {
    [$designer, $profile] = createTestDesigner();

    $response = $this->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => designerGqlQuery(),
        'variables' => ['slug' => $profile->slug],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $data = $response->json('data.designer');

    expect($data['phone'])->toBe('+233241111111');
    expect($data['email'])->toBe('secret@example.com');
    expect((float) $data['locationLat'])->toEqual(5.6037);
    expect((float) $data['locationLng'])->toEqual(-0.1870);
    expect($data['addressLine'])->toBe('12 Independence Ave');
    expect($data['postalCode'])->toBe('GA-123-4567');
    expect($data['formattedAddress'])->toBe('12 Independence Ave, Accra, Ghana');
    expect($data['region'])->toBe('Greater Accra');
});

// ── `me` query ──────────────────────────────────────────────────────────────

it('returns sensitive fields on me query for the authenticated user', function (): void {
    $user = User::factory()->create([
        'phone' => '+233209999999',
        'email' => 'me@example.com',
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'query { me { phone email } }',
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.me.phone'))->toBe('+233209999999');
    expect($response->json('data.me.email'))->toBe('me@example.com');
});

it('returns the full saved location on me so profile edit can rehydrate it', function (): void {
    $user = User::factory()->create([
        'city' => 'Accra',
        'region' => 'Greater Accra',
        'country_code' => 'GH',
        'location_lat' => 5.6037,
        'location_lng' => -0.1870,
        'address_line' => '12 Independence Ave',
        'postal_code' => 'GA-123-4567',
        'formatted_address' => '12 Independence Ave, Accra, Ghana',
    ]);

    $response = $this->actingAs($user, 'sanctum')->postJson('/graphql', [
        'query' => 'query { me {
            city region countryCode locationLat locationLng
            addressLine postalCode formattedAddress
        } }',
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    $me = $response->json('data.me');
    expect($me['city'])->toBe('Accra');
    expect($me['region'])->toBe('Greater Accra');
    expect($me['countryCode'])->toBe('GH');
    expect((float) $me['locationLat'])->toEqual(5.6037);
    expect((float) $me['locationLng'])->toEqual(-0.1870);
    expect($me['addressLine'])->toBe('12 Independence Ave');
    expect($me['postalCode'])->toBe('GA-123-4567');
    expect($me['formattedAddress'])->toBe('12 Independence Ave, Accra, Ghana');
});

// ── Order-context privacy (BE-NIDLO-PROFILE-05 / BE-M1) ─────────────────────
// The audit flagged that Order.client / Order.designer might re-expose phone
// and email to the other party. The UserPrivateField resolver rule is
// `viewer === user` which holds across ALL contexts. These tests pin the
// invariant so a future schema refactor (e.g., dedicated OrderParticipant
// type) doesn't accidentally relax it.

it('order.client.phone is null when the designer views the order', function (): void {
    $designer = User::factory()->designer()->create();
    \App\Models\DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $client = User::factory()->client()->create([
        'phone' => '+233241555111',
        'email' => 'client-secret@example.com',
    ]);
    $order = \App\Models\Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    $response = test()->actingAs($designer, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($id: ID!) {
                order(id: $id) {
                    id
                    client { id phone email }
                }
            }
        ',
        'variables' => ['id' => $order->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.order.client.id'))->toBe($client->id);
    expect($response->json('data.order.client.phone'))->toBeNull();
    expect($response->json('data.order.client.email'))->toBeNull();
});

it('order.designer.phone is null when the client views the order', function (): void {
    $designer = User::factory()->designer()->create([
        'phone' => '+233241555222',
        'email' => 'designer-secret@example.com',
    ]);
    \App\Models\DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $client = User::factory()->client()->create();
    $order = \App\Models\Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    $response = test()->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => '
            query ($id: ID!) {
                order(id: $id) {
                    id
                    designer { id phone email }
                }
            }
        ',
        'variables' => ['id' => $order->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.order.designer.id'))->toBe($designer->id);
    expect($response->json('data.order.designer.phone'))->toBeNull();
    expect($response->json('data.order.designer.email'))->toBeNull();
});

it('me { ...own phone/email } stays available even when fetched via order shape', function (): void {
    // A client viewing their own order. The `client` slot maps to themselves,
    // so `client.phone` IS visible. This pins that the viewer-id check works
    // for self-referencing order joins too.
    $designer = User::factory()->designer()->create();
    \App\Models\DesignerProfile::factory()->create(['user_id' => $designer->id]);
    $client = User::factory()->client()->create([
        'phone' => '+233241555333',
        'email' => 'self@example.com',
    ]);
    $order = \App\Models\Order::factory()->create([
        'client_id' => $client->id,
        'designer_id' => $designer->id,
    ]);

    $response = test()->actingAs($client, 'sanctum')->postJson('/graphql', [
        'query' => 'query ($id: ID!) { order(id: $id) { client { phone email } } }',
        'variables' => ['id' => $order->id],
    ]);

    $response->assertOk()->assertJsonMissingPath('errors');
    expect($response->json('data.order.client.phone'))->toBe('+233241555333');
    expect($response->json('data.order.client.email'))->toBe('self@example.com');
});
