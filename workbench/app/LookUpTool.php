<?php

namespace Workbench\App;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/**
 * For the demo only: a tool that names two arguments, so that a tool node's panel has rows to fill (the flow `rated`),
 * and that later versions of the flow `customer-note` call. It looks nothing up and answers "The demo looks nothing up."
 */
final class LookUpTool implements Tool
{
    public function name(): string
    {
        return 'look_up';
    }

    public function description(): string
    {
        return 'Looks a topic up in the shop notes.';
    }

    public function handle(Request $request): string
    {
        return 'The demo looks nothing up.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'topic' => $schema->string()->description('What to look up.')->required(),
            'language' => $schema->string()->description('The language of the notes to read.'),
        ];
    }
}
