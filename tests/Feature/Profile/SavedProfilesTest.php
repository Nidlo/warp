<?php

declare(strict_types=1);

use App\Enums\FeatureKey;
use App\Models\DesignerProfile;
use App\Models\Organization;
use App\Models\SavedProfile;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use App\Services\Auth\AccountAnonymizer;
use App\Services\FeatureSwitches;
use App\Services\Profile\SavedProfileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const SAVED_LIST = '{ savedProfiles { designers { id displayName slug city pricingMin pricingMax ratingAvg totalReviews } ateliers { id name slug city logoUrl } } }';

beforeEach(function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
    $this->client = User::factory()->client()->create();
    $this->designer = savedDesigner(['display_name' => 'Ama Owusu']);
    $this->atelier = app(AtelierService::class)->create(savedDesigner(), ['name' => 'Kente House', 'city' => 'Accra']);
});

function savedDesigner(array $profile = [], array $user = []): User
{
    $designer = User::factory()->designer()->create($user);
    DesignerProfile::factory()->complete()->create(['user_id' => $designer->id] + $profile);

    return $designer;
}

function savedGql(?User $viewer, string $query, array $variables = []): TestResponse
{
    if ($viewer !== null) {
        test()->actingAs($viewer);
    }

    return test()->postJson('/graphql', compact('query', 'variables'));
}

function saveDesigner(?User $viewer, string $id, bool $saved = true): TestResponse
{
    return savedGql($viewer, 'mutation ($id: ID!, $saved: Boolean!) { setDesignerSaved(designerId: $id, saved: $saved) }', compact('id', 'saved'));
}

function saveAtelier(?User $viewer, string $id, bool $saved = true): TestResponse
{
    return savedGql($viewer, 'mutation ($id: ID!, $saved: Boolean!) { setAtelierSaved(atelierId: $id, saved: $saved) }', compact('id', 'saved'));
}

it('saves a designer and an atelier', function (): void {
    saveDesigner($this->client, $this->designer->id)->assertJsonPath('data.setDesignerSaved', true);
    saveAtelier($this->client, $this->atelier->id)->assertJsonPath('data.setAtelierSaved', true);

    savedGql($this->client, SAVED_LIST)
        ->assertJsonMissingPath('errors')
        ->assertJsonCount(1, 'data.savedProfiles.designers')
        ->assertJsonPath('data.savedProfiles.designers.0.displayName', 'Ama Owusu')
        ->assertJsonCount(1, 'data.savedProfiles.ateliers')
        ->assertJsonPath('data.savedProfiles.ateliers.0.name', 'Kente House');
    expect(savedGql($this->client, '{ savedProfileIds }')->json('data.savedProfileIds'))
        ->toEqualCanonicalizing([$this->designer->id, $this->atelier->id]);
});

it('removes what was saved', function (): void {
    saveDesigner($this->client, $this->designer->id);
    saveAtelier($this->client, $this->atelier->id);

    saveDesigner($this->client, $this->designer->id, false)->assertJsonPath('data.setDesignerSaved', false);
    saveAtelier($this->client, $this->atelier->id, false)->assertJsonPath('data.setAtelierSaved', false);

    expect(SavedProfile::query()->count())->toBe(0);
});

it('keeps one row when the same profile is saved twice', function (): void {
    saveDesigner($this->client, $this->designer->id);
    saveDesigner($this->client, $this->designer->id)->assertJsonPath('data.setDesignerSaved', true);

    expect($this->client->savedProfiles()->count())->toBe(1);
});

it('accepts removing something that was never saved', function (): void {
    saveDesigner($this->client, $this->designer->id, false)
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.setDesignerSaved', false);
});

it('lists the newest first', function (): void {
    $second = savedDesigner(['display_name' => 'Kojo Mensah']);
    saveDesigner($this->client, $this->designer->id);
    saveDesigner($this->client, $second->id);

    savedGql($this->client, SAVED_LIST)
        ->assertJsonPath('data.savedProfiles.designers.0.id', $second->id)
        ->assertJsonPath('data.savedProfiles.designers.1.id', $this->designer->id);
});

it('refuses someone signed out', function (string $query): void {
    expect(savedGql(null, $query)->json('errors.0.message'))->toBe('Unauthenticated.');
})->with([
    'the list' => SAVED_LIST,
    'the ids' => '{ savedProfileIds }',
    'saving a designer' => 'mutation { setDesignerSaved(designerId: "x", saved: true) }',
    'saving an atelier' => 'mutation { setAtelierSaved(atelierId: "x", saved: true) }',
]);

it('shows people only what they saved themselves', function (): void {
    SavedProfile::factory()->create(['designer_id' => $this->designer->id]);

    savedGql($this->client, SAVED_LIST)->assertJsonPath('data.savedProfiles.designers', []);
    savedGql($this->client, '{ savedProfileIds }')->assertJsonPath('data.savedProfileIds', []);
});

it('refuses a designer the public cannot open', function (Closure $id): void {
    expect(saveDesigner($this->client, $id())->json('errors.0.message'))->toBe(SavedProfileService::UNAVAILABLE)
        ->and(SavedProfile::query()->count())->toBe(0);
})->with([
    'unknown' => [fn (): string => fake()->uuid()],
    'not a uuid' => [fn (): string => 'nope'],
    'someone without a designer profile' => [fn (): string => User::factory()->create()->id],
]);

it('refuses an unknown atelier', function (): void {
    expect(saveAtelier($this->client, fake()->uuid())->json('errors.0.message'))->toBe(SavedProfileService::UNAVAILABLE);
});

it('refuses an atelier while ateliers are off', function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, false);

    expect(saveAtelier($this->client, $this->atelier->id)->json('errors.0.message'))->toBe(SavedProfileService::UNAVAILABLE)
        ->and(SavedProfile::query()->count())->toBe(0);
});

it('stops at the limit, but still lets people remove', function (): void {
    SavedProfile::factory()
        ->count(SavedProfileService::MAX_SAVED)
        ->sequence(fn (): array => ['designer_id' => User::factory()->designer()])
        ->create(['user_id' => $this->client->id]);

    expect(saveDesigner($this->client, $this->designer->id)->json('errors.0.message'))->toBe(SavedProfileService::LIMIT_REACHED);

    saveDesigner($this->client, (string) $this->client->savedProfiles()->first()?->designer_id, false);
    saveDesigner($this->client, $this->designer->id)->assertJsonPath('data.setDesignerSaved', true);
});

it('drops designers who left and ateliers that closed', function (): void {
    $deletedUser = savedDesigner();
    saveDesigner($this->client, $this->designer->id);
    saveDesigner($this->client, $deletedUser->id);
    saveAtelier($this->client, $this->atelier->id);

    $this->designer->designerProfile()->delete();
    $deletedUser->delete();
    Organization::query()->findOrFail($this->atelier->id)->delete();

    savedGql($this->client, SAVED_LIST)
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.savedProfiles.designers', [])
        ->assertJsonPath('data.savedProfiles.ateliers', []);
    saveDesigner($this->client, $deletedUser->id, false)->assertJsonPath('data.setDesignerSaved', false);
});

it('hides ateliers while ateliers are off', function (): void {
    saveAtelier($this->client, $this->atelier->id);
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, false);

    savedGql($this->client, SAVED_LIST)->assertJsonPath('data.savedProfiles.ateliers', []);
});

it('keeps private sections of a designer private', function (): void {
    $private = savedDesigner(['public_visibility' => ['city' => false, 'pricing' => false, 'stats' => false]], ['city' => 'Kumasi']);
    DesignerProfile::query()->where('user_id', $private->id)->update(['rating_avg' => 4.5, 'total_reviews' => 8]);
    saveDesigner($this->client, $private->id);

    savedGql($this->client, SAVED_LIST)
        ->assertJsonPath('data.savedProfiles.designers.0.city', null)
        ->assertJsonPath('data.savedProfiles.designers.0.pricingMin', null)
        ->assertJsonPath('data.savedProfiles.designers.0.pricingMax', null)
        ->assertJsonPath('data.savedProfiles.designers.0.ratingAvg', 0)
        ->assertJsonPath('data.savedProfiles.designers.0.totalReviews', 0);
});

it('loads the list in a fixed number of queries', function (): void {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        savedGql($this->client, SAVED_LIST)->assertJsonMissingPath('errors');

        return count(DB::getQueryLog());
    };
    saveDesigner($this->client, $this->designer->id);
    saveAtelier($this->client, $this->atelier->id);
    $withOne = $count();

    foreach (range(1, 4) as $i) {
        saveDesigner($this->client, savedDesigner()->id);
        saveAtelier($this->client, app(AtelierService::class)->create(savedDesigner(), ['name' => "House {$i}"])->id);
    }

    expect($count())->toBeLessThanOrEqual($withOne);
});

it('clears the list when the account is erased', function (): void {
    saveDesigner($this->client, $this->designer->id);

    app(AccountAnonymizer::class)->anonymize($this->client);

    expect(SavedProfile::query()->count())->toBe(0);
});
