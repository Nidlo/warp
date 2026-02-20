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

#[Description('Run database migrations. Optionally seed or fresh migrate.')]
#[IsDestructive]
class RunMigrations extends Tool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'seed' => $schema->boolean()->description('Run seeders after migration'),
            'fresh' => $schema->boolean()->description('Drop all tables and re-run migrations (destructive)'),
            'env' => $schema->string()->description('Environment to run against (e.g. "testing")'),
        ];
    }

    public function handle(Request $request): Response
    {
        $args = ['--force' => true, '--no-interaction' => true];

        if ($request->get('seed', false)) {
            $args['--seed'] = true;
        }

        if ($env = $request->get('env')) {
            $args['--env'] = $env;
        }

        $command = $request->get('fresh', false) ? 'migrate:fresh' : 'migrate';

        Artisan::call($command, $args);

        return Response::text(Artisan::output());
    }
}
