<?php

declare(strict_types=1);

namespace App\Mcp\Prompts;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Prompts\Argument;

#[Description('Generate a scaffolding plan for a new feature including model, migration, GraphQL type, service, and repository.')]
class ScaffoldFeature extends Prompt
{
    public function arguments(): array
    {
        return [
            new Argument(
                name: 'feature_name',
                description: 'The name of the feature (e.g. "Order", "DesignerProfile")',
                required: true,
            ),
            new Argument(
                name: 'description',
                description: 'A brief description of what this feature does',
                required: true,
            ),
        ];
    }

    public function handle(Request $request): Response
    {
        $name = $request->get('feature_name');
        $description = $request->get('description');

        $prompt = <<<PROMPT
        You are scaffolding a new feature for StitchHub, a platform connecting clients with custom fashion designers in Ghana/West Africa.

        Feature: {$name}
        Description: {$description}

        Generate the following for this feature, following StitchHub conventions:

        1. **Eloquent Model** (`app/Models/{$name}.php`)
           - Use `declare(strict_types=1)`
           - Define fillable fields, casts, and relationships
           - All monetary values in pesewas (integer)
           - Use JSONB columns for flexible data (measurements, blueprints)

        2. **Migration** (`database/migrations/`)
           - PostgreSQL-compatible
           - Use appropriate column types (jsonb, timestamps, foreign keys)

        3. **GraphQL Type** (`graphql/types/{$name}.graphql`)
           - camelCase field names, PascalCase type names
           - Include relationships as nested types

        4. **GraphQL Mutations** (`graphql/mutations/{$name}.graphql`)
           - Create, update, delete mutations with input types
           - Server-side validation on all mutations

        5. **GraphQL Queries** (`graphql/queries/{$name}.graphql`)
           - List (with pagination) and single-item queries

        6. **Service** (`app/Services/{$name}Service.php`)
           - Business logic layer following SOLID principles

        7. **Repository** (`app/Repositories/{$name}Repository.php`)
           - Data access layer using Eloquent ORM (no raw SQL)

        8. **Pest Tests** (`tests/Feature/{$name}Test.php`)
           - Use Pest syntax with `--env=testing`
           - Cover CRUD operations via GraphQL

        Output the complete file contents for each, ready to be saved.
        PROMPT;

        return Response::text($prompt);
    }
}
