<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/** A laravel/ai tool that counts its calls, so a test can tell whether the SDK ran it. */
class LookupTool implements Tool
{
    public static int $calls = 0;

    /** The name the model sees; without it the SDK would use the class basename. */
    public function name(): string
    {
        return 'lookup';
    }

    public function description(): string
    {
        return 'Looks a word up.';
    }

    public function handle(Request $request): string
    {
        static::$calls++;

        return 'found '.$request['q'];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['q' => $schema->string()->required()];
    }
}
