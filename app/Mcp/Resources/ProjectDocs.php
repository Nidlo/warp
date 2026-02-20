<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use Illuminate\Support\Facades\File;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Support\UriTemplate;

#[Description('Read project documentation sections from the docs/ directory.')]
class ProjectDocs extends Resource implements HasUriTemplate
{
    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('docs://project/{section}');
    }

    public function handle(Request $request): Response
    {
        $section = $request->get('section', '');
        $docsPath = base_path('../docs');

        if ($section === '' || $section === 'index') {
            $files = File::glob($docsPath.'/section-*.md');
            $sections = array_map(
                fn (string $file) => basename($file, '.md'),
                $files,
            );

            return Response::text("Available documentation sections:\n\n".implode("\n", $sections));
        }

        $filePath = $docsPath.'/section-'.$section.'.md';

        if (! File::exists($filePath)) {
            $filePath = $docsPath.'/'.$section.'.md';
        }

        if (! File::exists($filePath)) {
            return Response::text("Error: Documentation section '{$section}' not found.");
        }

        return Response::text(File::get($filePath));
    }
}
