<?php

declare(strict_types=1);

use App\Enums\FeatureKey;
use App\GraphQL\Directives\FeatureDirective;
use App\Models\Organization;
use App\Models\User;
use App\Services\FeatureSwitches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Nuwave\Lighthouse\Testing\MocksResolvers;
use Nuwave\Lighthouse\Testing\UsesTestSchema;

uses(RefreshDatabase::class, UsesTestSchema::class, MocksResolvers::class);

beforeEach(function (): void {
    config(['lighthouse.schema_cache.enable' => false]);
    $this->schema = /** @lang GraphQL */ '
        type Query { ping: Boolean }
        type Mutation {
            createAtelier: Boolean! @feature(key: "ateliers") @mock
            assignOrder(atelierId: ID!): Boolean! @feature(key: "team_production", atelierArg: "atelierId") @mock
        }
    ';
    $this->setUpTestSchema();

    $this->user = User::factory()->create();
    $this->atelier = Organization::create(['name' => 'Kente House', 'owner_id' => $this->user->id]);
    $this->actingAs($this->user, 'web');
});

it('refuses a switched-off mutation and never runs it', function (): void {
    $this->mockResolverExpects($this->never());

    $this->postJson('/graphql', ['query' => 'mutation { createAtelier }'])
        ->assertJsonPath('errors.0.message', FeatureDirective::UNAVAILABLE)
        ->assertJsonPath('data', null);
});

it('runs the mutation once the feature is on for the caller', function (): void {
    $this->mockResolver(true);
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, false, [$this->user->id]);

    $this->postJson('/graphql', ['query' => 'mutation { createAtelier }'])
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.createAtelier', true);
});

it('uses the atelier named in the arguments', function (): void {
    $this->mockResolver(true);
    app(FeatureSwitches::class)->update(FeatureKey::TeamProduction, false, [], [$this->atelier->id]);
    $other = Organization::create(['name' => 'Batik Lane', 'owner_id' => $this->user->id]);
    $query = 'mutation ($id: ID!) { assignOrder(atelierId: $id) }';

    $this->postJson('/graphql', ['query' => $query, 'variables' => ['id' => $this->atelier->id]])
        ->assertJsonPath('data.assignOrder', true);

    $this->postJson('/graphql', ['query' => $query, 'variables' => ['id' => $other->id]])
        ->assertJsonPath('errors.0.message', FeatureDirective::UNAVAILABLE);
});
