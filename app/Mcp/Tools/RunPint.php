<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Symfony\Component\Process\Process;

#[Description('Run Laravel Pint code formatter. Use dry-run to preview changes without applying them.')]
#[IsDestructive]
class RunPint extends Tool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'dry_run' => $schema->boolean()->description('Preview changes without applying them (--test flag)'),
            'path' => $schema->string()->description('Specific file or directory to format'),
        ];
    }

    public function handle(Request $request): Response
    {
        $command = ['./vendor/bin/pint'];

        if ($request->get('dry_run', false)) {
            $command[] = '--test';
        }

        if ($path = $request->get('path')) {
            $command[] = $path;
        }

        $process = new Process($command, base_path());
        $process->setTimeout(60);
        $process->run();

        $output = $process->getOutput().$process->getErrorOutput();

        return Response::text($output);
    }
}
