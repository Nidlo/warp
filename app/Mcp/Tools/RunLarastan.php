<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Symfony\Component\Process\Process;

#[Description('Run Larastan (PHPStan) static analysis on the codebase.')]
#[IsReadOnly]
class RunLarastan extends Tool
{
    public function handle(Request $request): Response
    {
        $process = new Process(
            ['./vendor/bin/phpstan', 'analyse', '--no-progress', '--error-format=table'],
            base_path(),
        );
        $process->setTimeout(120);
        $process->run();

        $output = $process->getOutput().$process->getErrorOutput();

        return Response::text($output);
    }
}
