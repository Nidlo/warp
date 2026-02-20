<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Artisan;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Description('Scaffold an Eloquent model with optional migration, factory, seeder, and controller.')]
#[IsDestructive]
class MakeModel extends Tool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('The model class name (e.g. "Order", "DesignerProfile")')->required(),
            'migration' => $schema->boolean()->description('Generate a migration file'),
            'factory' => $schema->boolean()->description('Generate a factory class'),
            'seeder' => $schema->boolean()->description('Generate a seeder class'),
            'controller' => $schema->boolean()->description('Generate a resource controller'),
        ];
    }

    public function handle(Request $request): Response
    {
        $name = $request->get('name');

        if (empty($name)) {
            return Response::text('Error: Model name is required.');
        }

        $args = ['name' => $name];

        if ($request->get('migration', false)) {
            $args['--migration'] = true;
        }
        if ($request->get('factory', false)) {
            $args['--factory'] = true;
        }
        if ($request->get('seeder', false)) {
            $args['--seed'] = true;
        }
        if ($request->get('controller', false)) {
            $args['--controller'] = true;
        }

        Artisan::call('make:model', $args);

        return Response::text(Artisan::output());
    }
}
