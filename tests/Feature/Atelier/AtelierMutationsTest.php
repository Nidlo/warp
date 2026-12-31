<?php

declare(strict_types=1);

use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Filament\Resources\OrganizationResource;
use App\Filament\Resources\OrganizationResource\Pages\ListOrganizations;
use App\Http\Middleware\ResolveActiveContext;
use App\Models\AuditLog;
use App\Models\DesignerProfile;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use App\Services\FeatureSwitches;
use App\Services\Media\ImageKitService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
    $this->designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $this->designer->id]);
});

function atelierGql(User $user, string $query, array $variables = []): \Illuminate\Testing\TestResponse
{
    return test()->actingAs($user, 'sanctum')->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
}

function makeAtelier(User $owner, string $name = 'Kente House'): Organization
{
    return app(AtelierService::class)->create($owner, ['name' => $name]);
}

function roleOf(Organization $atelier, User $user): ?DefaultAtelierRole
{
    return $atelier->members()->where('user_id', $user->id)->with('atelierRole')->first()?->atelierRole?->default_key;
}

const CREATE_ATELIER = 'mutation ($input: AtelierInput!) { createAtelier(input: $input) { id name city isOwner } }';

it('creates an atelier owned by the designer, with an owner membership', function (): void {
    $response = atelierGql($this->designer, CREATE_ATELIER, ['input' => ['name' => ' Kente House ', 'city' => 'Accra', 'description' => 'Bridal and kente']])
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.createAtelier.name', 'Kente House')
        ->assertJsonPath('data.createAtelier.isOwner', true);

    $atelier = Organization::query()->findOrFail($response->json('data.createAtelier.id'));
    expect($atelier->owner_id)->toBe($this->designer->id)
        ->and(roleOf($atelier, $this->designer))->toBe(DefaultAtelierRole::Owner)
        ->and(AuditLog::query()->where('action', 'atelier.created')->where('subject_id', $atelier->id)->exists())->toBeTrue();
});

it('asks a client without a designer profile to set one up first', function (): void {
    $client = User::factory()->client()->create();

    atelierGql($client, CREATE_ATELIER, ['input' => ['name' => 'Kente House']])
        ->assertJsonPath('errors.0.message', AtelierService::NEEDS_DESIGNER);

    expect(Organization::query()->count())->toBe(0);
});

it('refuses to create an atelier while ateliers are switched off', function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::Ateliers, false);

    atelierGql($this->designer, CREATE_ATELIER, ['input' => ['name' => 'Kente House']])
        ->assertJsonPath('errors.0.message', "This feature isn't available yet");
});

it('rejects a name that is too short and a country Nidlo does not work in', function (): void {
    $errors = atelierGql($this->designer, CREATE_ATELIER, ['input' => ['name' => 'K', 'countryCode' => 'ZZ']])
        ->json('errors.0.extensions.validation');

    expect($errors)->toHaveKeys(['name', 'countryCode'])
        ->and($errors['countryCode'][0])->toBe('Pick a country Nidlo works in.')
        ->and(Organization::query()->count())->toBe(0);
});

it('lets only the owner edit the atelier', function (): void {
    $atelier = makeAtelier($this->designer);
    $member = User::factory()->create();
    OrganizationMember::create(['organization_id' => $atelier->id, 'user_id' => $member->id, 'joined_at' => now()]);
    $query = 'mutation ($id: ID!, $input: AtelierInput!) { updateAtelier(id: $id, input: $input) { name } }';

    atelierGql($member, $query, ['id' => $atelier->id, 'input' => ['name' => 'Taken over']])
        ->assertJsonPath('errors.0.message', AtelierService::OWNER_ONLY);

    atelierGql($this->designer, $query, ['id' => $atelier->id, 'input' => ['name' => 'Kente House Accra']])
        ->assertJsonPath('data.updateAtelier.name', 'Kente House Accra');
});

it('answers the same for a foreign atelier as for a missing one', function (string $id): void {
    $stranger = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $stranger->id]);
    $foreign = makeAtelier($stranger, 'Batik Lane');

    atelierGql($this->designer, 'query ($id: ID!) { atelier(id: $id) { name } }', ['id' => $id === 'foreign' ? $foreign->id : $id])
        ->assertJsonPath('errors.0.message', ResolveActiveContext::NO_ACCESS);
})->with(['foreign', '00000000-0000-4000-8000-000000000000']);

it('transfers ownership to a member with a designer profile only', function (): void {
    $atelier = makeAtelier($this->designer);
    $member = User::factory()->designer()->create();
    OrganizationMember::create(['organization_id' => $atelier->id, 'user_id' => $member->id, 'joined_at' => now()]);
    $query = 'mutation ($id: ID!, $to: ID!) { transferAtelier(id: $id, newOwnerId: $to) { isOwner } }';

    atelierGql($this->designer, $query, ['id' => $atelier->id, 'to' => $member->id])
        ->assertJsonPath('errors.0.message', 'The new owner needs a designer profile');

    DesignerProfile::factory()->create(['user_id' => $member->id]);
    atelierGql($this->designer, $query, ['id' => $atelier->id, 'to' => $member->id])
        ->assertJsonPath('data.transferAtelier.isOwner', false);

    expect($atelier->fresh()->owner_id)->toBe($member->id)
        ->and(roleOf($atelier, $this->designer))->toBe(DefaultAtelierRole::Admin)
        ->and(roleOf($atelier, $member))->toBe(DefaultAtelierRole::Owner);
});

it('refuses to transfer to someone outside the atelier', function (): void {
    $atelier = makeAtelier($this->designer);
    $outsider = User::factory()->create();

    atelierGql($this->designer, 'mutation ($id: ID!, $to: ID!) { transferAtelier(id: $id, newOwnerId: $to) { id } }', ['id' => $atelier->id, 'to' => $outsider->id])
        ->assertJsonPath('errors.0.message', 'The new owner must already be a member of the atelier');
});

it('closes the atelier so it leaves every switcher', function (): void {
    $atelier = makeAtelier($this->designer);
    app(FeatureSwitches::class)->update(FeatureKey::AccountSwitcher, true);

    atelierGql($this->designer, 'mutation ($id: ID!) { closeAtelier(id: $id) }', ['id' => $atelier->id])
        ->assertJsonPath('data.closeAtelier', true);

    expect($atelier->fresh()->trashed())->toBeTrue();
    $names = array_column(atelierGql($this->designer, '{ myContexts { name } }')->json('data.myContexts'), 'name');
    expect($names)->not->toContain('Kente House');
});

it('uploads a logo for the owner', function (): void {
    $atelier = makeAtelier($this->designer);
    $mock = Mockery::mock(ImageKitService::class);
    $mock->shouldReceive('upload')->once()->andReturn(['url' => 'https://ik.imagekit.io/x/ateliers/logo.jpg', 'thumbnail_url' => '', 'public_id' => 'logo_1', 'tags' => []]);
    $this->app->instance(ImageKitService::class, $mock);

    $this->actingAs($this->designer, 'sanctum')->call('POST', '/graphql', [
        'operations' => json_encode([
            'query' => 'mutation ($id: ID!, $file: Upload!) { updateAtelierLogo(id: $id, file: $file) { logoUrl } }',
            'variables' => ['id' => $atelier->id, 'file' => null],
        ]),
        'map' => json_encode(['0' => ['variables.file']]),
    ], [], ['0' => UploadedFile::fake()->image('logo.jpg', 600, 600)], ['CONTENT_TYPE' => 'multipart/form-data'])
        ->assertJsonMissingPath('errors')
        ->assertJsonPath('data.updateAtelierLogo.logoUrl', 'https://ik.imagekit.io/x/ateliers/logo.jpg');

    expect($atelier->fresh()->logo_public_id)->toBe('logo_1');
});

it('shows ateliers to staff read only', function (): void {
    Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');
    makeAtelier($this->designer);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs($admin);

    Livewire::test(ListOrganizations::class)->assertOk()->assertSee('Kente House');
    expect(OrganizationResource::getPages())->toHaveKeys(['index', 'view'])
        ->and(OrganizationResource::getPages())->not->toHaveKey('edit');
});
