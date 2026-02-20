<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use Illuminate\Support\Facades\File;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Description('Read the full GraphQL schema definition files.')]
#[Uri('schema://graphql')]
class GraphqlSchema extends Resource
{
    public function handle(Request $request): Response
    {
        $graphqlPath = base_path('graphql');
        $output = '';

        $mainSchema = $graphqlPath.'/schema.graphql';
        if (File::exists($mainSchema)) {
            $output .= "=== schema.graphql ===\n".File::get($mainSchema)."\n\n";
        }

        foreach (['types', 'queries', 'mutations'] as $dir) {
            $dirPath = $graphqlPath.'/'.$dir;
            if (! File::isDirectory($dirPath)) {
                continue;
            }

            $files = File::glob($dirPath.'/*.graphql');
            foreach ($files as $file) {
                $relativeName = $dir.'/'.basename($file);
                $output .= "=== {$relativeName} ===\n".File::get($file)."\n\n";
            }
        }

        if ($output === '') {
            return Response::text('No GraphQL schema files found.');
        }

        return Response::text($output);
    }
}
