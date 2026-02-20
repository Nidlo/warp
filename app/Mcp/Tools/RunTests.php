<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Symfony\Component\Process\Process;

#[Description('Run Pest tests. Optionally filter by path or test name.')]
#[IsReadOnly]
class RunTests extends Tool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'path' => $schema->string()->description('Test path relative to project root (e.g. tests/Feature/UserTest.php)'),
            'filter' => $schema->string()->description('Filter tests by name (passed to --filter)'),
        ];
    }

    public function handle(Request $request): Response
    {
        $command = ['./vendor/bin/pest', '--env=testing', '--colors=never'];

        if ($path = $request->get('path')) {
            $command[] = $path;
        }

        if ($filter = $request->get('filter')) {
            $command[] = '--filter='.$filter;
        }

        $process = new Process($command, base_path());
        $process->setTimeout(120);
        $process->run();

        $output = $process->getOutput().$process->getErrorOutput();

        return Response::text($output);
    }
}
