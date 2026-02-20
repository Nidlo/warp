<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Support\Facades\Artisan;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List all registered routes in the application.')]
#[IsReadOnly]
class ListRoutes extends Tool
{
    public function handle(Request $request): Response
    {
        Artisan::call('route:list', ['--json' => true]);

        return Response::text(Artisan::output());
    }
}
