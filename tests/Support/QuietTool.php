<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Contracts\JsonSchema\JsonSchema;

/** A tool whose schema names no argument; a run still hands it every argument its node gives. */
class QuietTool extends LookupTool
{
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
