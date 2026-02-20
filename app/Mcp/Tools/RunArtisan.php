<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Artisan;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description('Run an artisan command. Dangerous commands are blocked for safety.')]
class RunArtisan extends Tool
{
    private const DENIED_COMMANDS = [
        'down',
        'db:wipe',
        'env',
        'key:generate',
        'storage:link',
        'schedule:run',
        'queue:work',
        'queue:listen',
        'serve',
        'reverb:start',
    ];

    private const DENIED_PREFIXES = [
        'vendor:',
        'passport:',
    ];

    public function schema(JsonSchema $schema): array
    {
        return [
            'command' => $schema->string()->description('The artisan command to run (e.g. "make:migration create_orders_table")')->required(),
        ];
    }

    public function handle(Request $request): Response
    {
        $command = trim($request->get('command', ''));

        if ($command === '') {
            return Response::text('Error: Command is required.');
        }

        $baseCommand = explode(' ', $command)[0];

        if (in_array($baseCommand, self::DENIED_COMMANDS, true)) {
            return Response::text("Error: The command '{$baseCommand}' is not allowed for safety reasons.");
        }

        foreach (self::DENIED_PREFIXES as $prefix) {
            if (str_starts_with($baseCommand, $prefix)) {
                return Response::text("Error: Commands starting with '{$prefix}' are not allowed.");
            }
        }

        try {
            $exitCode = Artisan::call($command);
            $output = Artisan::output();

            return Response::text("Exit code: {$exitCode}\n\n{$output}");
        } catch (\Throwable $e) {
            return Response::text('Error: '.$e->getMessage());
        }
    }
}
