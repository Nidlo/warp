<?php

declare(strict_types=1);

use App\Enums\DefaultAtelierRole;
use App\Enums\FeatureKey;
use App\Models\DesignerProfile;
use App\Models\OrganizationMember;
use App\Models\StageTemplate;
use App\Models\User;
use App\Services\Atelier\AtelierService;
use App\Services\FeatureSwitches;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

const CREATE_TEMPLATE = 'mutation ($atelierId: ID, $input: StageTemplateInput!) { createStageTemplate(atelierId: $atelierId, input: $input) { id name isDefault steps { name position mapsTo } } }';
const UPDATE_TEMPLATE = 'mutation ($id: ID!, $input: StageTemplateInput!) { updateStageTemplate(id: $id, input: $input) { id name steps { name } } }';
const DELETE_TEMPLATE = 'mutation ($id: ID!) { deleteStageTemplate(id: $id) }';
const DEFAULT_TEMPLATE = 'mutation ($atelierId: ID, $templateId: ID) { setDefaultStageTemplate(atelierId: $atelierId, templateId: $templateId) }';
const LIST_TEMPLATES = 'query ($atelierId: ID) { stageTemplates(atelierId: $atelierId) { id name isDefault steps { name mapsTo } } }';

beforeEach(function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::TeamProduction, true);
    $this->designer = User::factory()->designer()->create();
    DesignerProfile::factory()->create(['user_id' => $this->designer->id]);
});

it('creates a designer template with stages in order', function (): void {
    $template = templateGql($this->designer, CREATE_TEMPLATE, ['input' => beadingTemplate()])
        ->assertJsonMissingPath('errors')
        ->json('data.createStageTemplate');

    expect($template['name'])->toBe('Beaded gowns')
        ->and($template['isDefault'])->toBeFalse()
        ->and(array_column($template['steps'], 'name'))->toBe(['Fabric', 'Cut', 'Sew', 'Bead', 'Press', 'Ready'])
        ->and(array_column($template['steps'], 'mapsTo'))->toBe(['fabric_ready', 'cutting', 'sewing', 'finishing', 'finishing', 'ready'])
        ->and(array_column($template['steps'], 'position'))->toBe([1, 2, 3, 4, 5, 6]);
});

it('refuses a template that leaves out a production status', function (): void {
    $input = beadingTemplate();
    $input['steps'][1]['mapsTo'] = 'fabric_ready';

    templateGql($this->designer, CREATE_TEMPLATE, ['input' => $input])
        ->assertJsonPath('errors.0.message', 'Give each of Fabric ready, Cutting, Sewing, Finishing and Ready at least one stage, in that order');
});

it('refuses stages that go backwards', function (): void {
    $input = beadingTemplate();
    $input['steps'][4]['mapsTo'] = 'cutting';

    templateGql($this->designer, CREATE_TEMPLATE, ['input' => $input])
        ->assertJsonPath('errors.0.message', 'Give each of Fabric ready, Cutting, Sewing, Finishing and Ready at least one stage, in that order');
});

it('refuses too few or too many stages', function (int $count): void {
    $input = ['name' => 'Odd', 'steps' => array_map(fn (int $i): array => ['name' => "Step {$i}", 'mapsTo' => 'ready'], range(1, $count))];

    templateGql($this->designer, CREATE_TEMPLATE, ['input' => $input])
        ->assertJsonPath('errors.0.message', 'A template has 5 to 20 stages');
})->with([4, 21]);

it('refuses a stage name over 40 characters', function (): void {
    $input = beadingTemplate();
    $input['steps'][0]['name'] = str_repeat('a', 41);

    templateGql($this->designer, CREATE_TEMPLATE, ['input' => $input])
        ->assertJsonPath('errors.0.message', 'Give each stage a name of up to 40 characters');
});

it('keeps one default per owner and can go back to Nidlo stages', function (): void {
    $first = StageTemplate::create(['user_id' => $this->designer->id, 'name' => 'First', 'is_default' => true]);
    $second = StageTemplate::create(['user_id' => $this->designer->id, 'name' => 'Second']);

    templateGql($this->designer, DEFAULT_TEMPLATE, ['templateId' => $second->id])->assertJsonMissingPath('errors');
    expect($first->refresh()->is_default)->toBeFalse()->and($second->refresh()->is_default)->toBeTrue();

    templateGql($this->designer, DEFAULT_TEMPLATE, ['templateId' => null])->assertJsonMissingPath('errors');
    expect($second->refresh()->is_default)->toBeFalse();
});

it('updates and deletes a template', function (): void {
    $id = templateGql($this->designer, CREATE_TEMPLATE, ['input' => beadingTemplate()])->json('data.createStageTemplate.id');
    $input = beadingTemplate();
    $input['name'] = 'Renamed';
    $input['steps'][3]['name'] = 'Embroider';

    $updated = templateGql($this->designer, UPDATE_TEMPLATE, ['id' => $id, 'input' => $input])
        ->assertJsonMissingPath('errors')->json('data.updateStageTemplate');
    expect($updated['name'])->toBe('Renamed')
        ->and(array_column($updated['steps'], 'name'))->toContain('Embroider');

    templateGql($this->designer, DELETE_TEMPLATE, ['id' => $id])->assertJsonPath('data.deleteStageTemplate', true);
    expect(StageTemplate::query()->find($id))->toBeNull();
});

it("hides another designer's template", function (): void {
    $template = StageTemplate::create(['user_id' => $this->designer->id, 'name' => 'Mine']);
    $other = User::factory()->designer()->create();

    templateGql($other, DELETE_TEMPLATE, ['id' => $template->id])
        ->assertJsonPath('errors.0.message', 'Stage template not found');
});

it('refuses personal templates for someone who is not a designer', function (): void {
    templateGql(User::factory()->client()->create(), CREATE_TEMPLATE, ['input' => beadingTemplate()])
        ->assertJsonPath('errors.0.message', 'Only designers can keep stage templates');
});

it('is refused while team production is switched off', function (): void {
    app(FeatureSwitches::class)->update(FeatureKey::TeamProduction, false);

    templateGql($this->designer, LIST_TEMPLATES, [])
        ->assertJsonPath('errors.0.message', "This feature isn't available yet");
});

describe('atelier templates', function (): void {
    beforeEach(function (): void {
        app(FeatureSwitches::class)->update(FeatureKey::Ateliers, true);
        $this->atelier = app(AtelierService::class)->create($this->designer, ['name' => 'Kente House']);
        $this->member = User::factory()->create();
        OrganizationMember::create([
            'organization_id' => $this->atelier->id,
            'user_id' => $this->member->id,
            'atelier_role_id' => $this->atelier->defaultRole(DefaultAtelierRole::Designer)->id,
            'joined_at' => now(),
        ]);
    });

    it('lets the owner create an atelier template that members can read', function (): void {
        templateGql($this->designer, CREATE_TEMPLATE, ['atelierId' => $this->atelier->id, 'input' => beadingTemplate()])
            ->assertJsonMissingPath('errors');

        $listed = templateGql($this->member, LIST_TEMPLATES, ['atelierId' => $this->atelier->id])
            ->assertJsonMissingPath('errors')->json('data.stageTemplates');

        expect(array_column($listed, 'name'))->toBe(['Beaded gowns']);
    });

    it('refuses a member whose role lacks manage_templates', function (): void {
        templateGql($this->member, CREATE_TEMPLATE, ['atelierId' => $this->atelier->id, 'input' => beadingTemplate()])
            ->assertJsonPath('errors.0.message', "You don't have permission to edit this atelier's stage templates");
    });

    it('lets an Admin member manage templates', function (): void {
        $admin = User::factory()->create();
        OrganizationMember::create([
            'organization_id' => $this->atelier->id,
            'user_id' => $admin->id,
            'atelier_role_id' => $this->atelier->defaultRole(DefaultAtelierRole::Admin)->id,
            'joined_at' => now(),
        ]);

        templateGql($admin, CREATE_TEMPLATE, ['atelierId' => $this->atelier->id, 'input' => beadingTemplate()])
            ->assertJsonMissingPath('errors');
    });

    it('keeps atelier and personal templates apart', function (): void {
        StageTemplate::create(['user_id' => $this->designer->id, 'name' => 'Personal']);
        StageTemplate::create(['organization_id' => $this->atelier->id, 'name' => 'Atelier']);

        $personal = templateGql($this->designer, LIST_TEMPLATES, [])->json('data.stageTemplates');

        expect(array_column($personal, 'name'))->toBe(['Personal']);
    });
});

/**
 * @return array{name: string, steps: list<array{name: string, mapsTo: string}>}
 */
function beadingTemplate(): array
{
    return [
        'name' => 'Beaded gowns',
        'steps' => [
            ['name' => 'Fabric', 'mapsTo' => 'fabric_ready'],
            ['name' => 'Cut', 'mapsTo' => 'cutting'],
            ['name' => 'Sew', 'mapsTo' => 'sewing'],
            ['name' => 'Bead', 'mapsTo' => 'finishing'],
            ['name' => 'Press', 'mapsTo' => 'finishing'],
            ['name' => 'Ready', 'mapsTo' => 'ready'],
        ],
    ];
}

/**
 * @param  array<string, mixed>  $variables
 */
function templateGql(User $user, string $query, array $variables): TestResponse
{
    return test()->actingAs($user, 'sanctum')->postJson('/graphql', ['query' => $query, 'variables' => $variables]);
}
