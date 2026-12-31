<?php

namespace NeuroMomentum\Plexus\Offers;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\JsonSchema\Types\UnionType;

/** The fields a run is given, as StartForm::rows() says them, as the JSON schema of a tool's arguments. */
final class Schema
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, Type>
     */
    public static function of(JsonSchema $schema, array $rows): array
    {
        $types = [];
        foreach ($rows as $row) {
            $types[$row['name']] = self::type($schema, $row)->required($row['required'] ?? false);
        }

        return $types;
    }

    private static function type(JsonSchema $schema, array $row): Type
    {
        $type = match ($row['type']) {
            'string' => $schema->string(),
            'number' => $schema->number(),
            'integer' => $schema->integer(),
            'boolean' => $schema->boolean(),
            'group' => $schema->object(self::of($schema, $row['fields'] ?? [])),
            // Every type by its name, as the schema classes have no type that names none.
            default => $schema->union(UnionType::SUPPORTED)->nullable(),
        };
        if (isset($row['one_of'])) {
            $type->enum($row['one_of']);
        }

        return ($row['list'] ?? false) ? $schema->array()->items($type) : $type;
    }
}
