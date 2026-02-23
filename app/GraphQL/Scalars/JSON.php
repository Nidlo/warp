<?php

declare(strict_types=1);

namespace App\GraphQL\Scalars;

use GraphQL\Error\Error;
use GraphQL\Language\AST\BooleanValueNode;
use GraphQL\Language\AST\FloatValueNode;
use GraphQL\Language\AST\IntValueNode;
use GraphQL\Language\AST\ListValueNode;
use GraphQL\Language\AST\NullValueNode;
use GraphQL\Language\AST\ObjectValueNode;
use GraphQL\Language\AST\StringValueNode;
use GraphQL\Type\Definition\ScalarType;

/**
 * Custom JSON scalar that handles both raw PHP values (from application/json
 * requests where variables are already decoded) and JSON strings.
 */
class JSON extends ScalarType
{
    public ?string $description = 'Arbitrary data encoded in JavaScript Object Notation. See https://www.json.org.';

    public function serialize(mixed $value): mixed
    {
        return $value;
    }

    public function parseValue(mixed $value): mixed
    {
        // Value is already decoded from the JSON request body — pass through.
        // This handles arrays, objects, numbers, booleans, and nulls directly.
        if (! is_string($value)) {
            return $value;
        }

        // If it's a string, attempt to decode it as JSON.
        $decoded = json_decode($value, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Error('Cannot represent value as JSON: ' . $value);
        }

        return $decoded;
    }

    public function parseLiteral(mixed $valueNode, ?array $variables = null): mixed
    {
        return match (true) {
            $valueNode instanceof StringValueNode => $this->parseJsonString($valueNode->value),
            $valueNode instanceof IntValueNode => (int) $valueNode->value,
            $valueNode instanceof FloatValueNode => (float) $valueNode->value,
            $valueNode instanceof BooleanValueNode => $valueNode->value,
            $valueNode instanceof NullValueNode => null,
            $valueNode instanceof ObjectValueNode => $this->parseObject($valueNode, $variables),
            $valueNode instanceof ListValueNode => $this->parseList($valueNode, $variables),
            default => throw new Error('Cannot represent value as JSON.'),
        };
    }

    private function parseJsonString(string $value): mixed
    {
        $decoded = json_decode($value, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return $value; // Return as plain string
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseObject(ObjectValueNode $node, ?array $variables): array
    {
        $result = [];

        foreach ($node->fields as $field) {
            $result[$field->name->value] = $this->parseLiteral($field->value, $variables);
        }

        return $result;
    }

    /**
     * @return array<int, mixed>
     */
    private function parseList(ListValueNode $node, ?array $variables): array
    {
        return array_map(
            fn ($item) => $this->parseLiteral($item, $variables),
            iterator_to_array($node->values),
        );
    }
}
