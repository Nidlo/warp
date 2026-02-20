<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use Illuminate\Support\Facades\File;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Description('Read the .env.example file for environment variable reference.')]
#[Uri('config://env-example')]
class EnvExample extends Resource
{
    public function handle(Request $request): Response
    {
        $path = base_path('.env.example');

        if (! File::exists($path)) {
            return Response::text('Error: .env.example file not found.');
        }

        return Response::text(File::get($path));
    }
}
