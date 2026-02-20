<?php

declare(strict_types=1);

namespace App\Mcp\Servers;

use App\Mcp\Prompts\ScaffoldFeature;
use App\Mcp\Resources\EnvExample;
use App\Mcp\Resources\GraphqlSchema;
use App\Mcp\Resources\ProjectDocs;
use App\Mcp\Tools\ListRoutes;
use App\Mcp\Tools\MakeModel;
use App\Mcp\Tools\QueryDatabase;
use App\Mcp\Tools\RunArtisan;
use App\Mcp\Tools\RunLarastan;
use App\Mcp\Tools\RunMigrations;
use App\Mcp\Tools\RunPint;
use App\Mcp\Tools\RunTests;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('StitchHub')]
#[Version('0.1.0')]
#[Instructions('StitchHub development server. Provides tools for running tests, formatting code, static analysis, database queries, scaffolding models, and running artisan commands. Resources expose project docs, GraphQL schema, and environment config.')]
class StitchHub extends Server
{
    protected array $tools = [
        RunTests::class,
        RunPint::class,
        RunLarastan::class,
        ListRoutes::class,
        RunMigrations::class,
        QueryDatabase::class,
        MakeModel::class,
        RunArtisan::class,
    ];

    protected array $resources = [
        ProjectDocs::class,
        GraphqlSchema::class,
        EnvExample::class,
    ];

    protected array $prompts = [
        ScaffoldFeature::class,
    ];
}
