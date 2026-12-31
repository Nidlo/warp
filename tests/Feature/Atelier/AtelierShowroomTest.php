<?php

declare(strict_types=1);

use App\Enums\FeatureKey;
use App\Models\DesignerProfile;
use App\Models\Order;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Review;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use App\Services\FeatureSwitches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
    $this->owner = User::factory()->designer()->create(['phone' => '+233241000001', 'email' => 'owner@example.com']);
    $this->ownerProfile = DesignerProfile::factory()->create(['user_id' => $this->owner->id, 'display_name' => 'Ama Owusu', 'is_accepting_orders' => true]);
    $this->atelier = app(AtelierService::class)->create($this->owner, ['name' => 'Kente House', 'city' => 'Accra', 'description' => 'Bridal']);
});

function showroom(string $slug, string $fields = 'name slug city description isAcceptingOrders members { displayName designerSlug isOwner } portfolio { url } ratingAvg totalReviews'): TestResponse
{
    return test()->postJson('/graphql', [
        'query' => 'query ($slug: String!) { atelierShowroom(slug: $slug) { '.$fields.' } }',
        'variables' => ['slug' => $slug],
    ]);
}

function addShowroomMember(Organization $atelier, bool $designer, array $profile = []): User
{
    $user = User::factory()->create();
    if ($designer) {
        DesignerProfile::factory()->create(['user_id' => $user->id] + $profile);
    }
    OrganizationMember::create(['organization_id' => $atelier->id, 'user_id' => $user->id, 'joined_at' => now()]);

    return $user;
}

it('shows the atelier to anyone, signed out', function (): void {
    showroom($this->atelier->slug)
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.atelierShowroom.name', 'Kente House')
        ->assertJsonPath('data.atelierShowroom.city', 'Accra')
        ->assertJsonPath('data.atelierShowroom.isAcceptingOrders', true)
        ->assertJsonPath('data.atelierShowroom.members.0.displayName', 'Ama Owusu')
        ->assertJsonPath('data.atelierShowroom.members.0.designerSlug', $this->ownerProfile->slug)
        ->assertJsonPath('data.atelierShowroom.members.0.isOwner', true);
});

it('lists only members with a designer profile, owner first', function (): void {
    addShowroomMember($this->atelier, designer: false);
    addShowroomMember($this->atelier, designer: true, profile: ['display_name' => 'Kojo Mensah']);

    showroom($this->atelier->slug)
        ->assertJsonPath('data.atelierShowroom.members.*.displayName', ['Ama Owusu', 'Kojo Mensah']);
});

it('leaves out the portfolio of a designer who keeps it private', function (): void {
    $image = fn (string $name): array => ['url' => "https://ik.imagekit.io/nidlo/{$name}.jpg", 'thumbnail_url' => null, 'caption' => $name];
    $this->ownerProfile->update(['portfolio_images' => [$image('kaba')]]);
    addShowroomMember($this->atelier, designer: true, profile: ['portfolio_images' => [$image('hidden')], 'public_visibility' => ['portfolio' => false]]);

    showroom($this->atelier->slug)
        ->assertJsonPath('data.atelierShowroom.portfolio', [['url' => 'https://ik.imagekit.io/nidlo/kaba.jpg']]);
});

it('shows reviews of the atelier orders only, with no contact details', function (): void {
    $client = User::factory()->client()->create(['phone' => '+233241000002', 'email' => 'client@example.com']);
    $atelierOrder = Order::factory()->create(['client_id' => $client->id, 'designer_id' => $this->owner->id, 'organization_id' => $this->atelier->id]);
    $personalOrder = Order::factory()->create(['client_id' => $client->id, 'designer_id' => $this->owner->id]);
    $review = Review::factory()->create(['order_id' => $atelierOrder->id, 'reviewer_id' => $client->id, 'designer_id' => $this->owner->id, 'rating' => 4]);
    Review::factory()->create(['order_id' => $personalOrder->id, 'reviewer_id' => $client->id, 'designer_id' => $this->owner->id, 'rating' => 1]);

    $response = showroom($this->atelier->slug, 'ratingAvg totalReviews reviews { id rating reviewer { phone email } }')
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.atelierShowroom.totalReviews', 1)
        ->assertJsonPath('data.atelierShowroom.ratingAvg', 4)
        ->assertJsonPath('data.atelierShowroom.reviews.0.id', $review->id);

    expect($response->getContent())
        ->not->toContain('+233241000001')->not->toContain('owner@example.com')
        ->not->toContain('+233241000002')->not->toContain('client@example.com');
});

it('answers null for an unknown or closed atelier', function (): void {
    showroom('no-such-atelier')->assertJsonPath('data.atelierShowroom', null);

    $this->atelier->delete();
    showroom($this->atelier->slug)->assertJsonPath('data.atelierShowroom', null);
});

it('answers null while ateliers are switched off', function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, false);

    showroom($this->atelier->slug)->assertJsonPath('data.atelierShowroom', null);
});

it('lists open atelier slugs for the sitemap only while ateliers are on for everyone', function (): void {
    $closed = app(AtelierService::class)->create($this->owner, ['name' => 'Batik Lane']);
    $closed->delete();

    test()->postJson('/graphql', ['query' => '{ atelierSlugs { slug } }'])
        ->assertJsonPath('data.atelierSlugs', [['slug' => $this->atelier->slug]]);

    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, false);
    test()->postJson('/graphql', ['query' => '{ atelierSlugs { slug } }'])
        ->assertJsonPath('data.atelierSlugs', []);
});
