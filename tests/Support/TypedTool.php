<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

/** A tool that declares a number, a list and a yes or no, and answers what it was given as JSON. */
class TypedTool extends LookupTool
{
    public function handle(Request $request): string
    {
        return (string) json_encode($request->all());
    }

    public function schema(JsonSchema $schema): array
    {
        return ['n' => $schema->integer(), 'tags' => $schema->array(), 'deep' => $schema->boolean()];
    }
}
