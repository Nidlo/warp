<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('Run a read-only SQL query against the database. Only SELECT statements are allowed.')]
#[IsReadOnly]
class QueryDatabase extends Tool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'sql' => $schema->string()->description('The SELECT SQL query to execute')->required(),
        ];
    }

    public function handle(Request $request): Response
    {
        $sql = trim($request->get('sql', ''));

        if ($sql === '' || ! preg_match('/^\s*SELECT\b/i', $sql)) {
            return Response::text('Error: Only SELECT queries are allowed.');
        }

        $forbidden = '/\b(INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|TRUNCATE|GRANT|REVOKE|EXEC)\b/i';
        if (preg_match($forbidden, $sql)) {
            return Response::text('Error: Query contains forbidden statements. Only SELECT queries are allowed.');
        }

        try {
            $results = DB::select($sql);

            return Response::json($results);
        } catch (\Throwable $e) {
            return Response::text('SQL Error: '.$e->getMessage());
        }
    }
}
