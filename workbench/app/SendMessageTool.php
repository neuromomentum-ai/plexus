<?php

namespace Workbench\App;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/**
 * For the demo only: the tool the demo's skill `draft-message` brings (workbench/resources/skills), so that the skill
 * may be ticked on an agent and a version may hold it. It sends nothing: the demo's Caller runs it only for the model
 * `demo-agent`, and it answers "The demo sends nothing."
 */
final class SendMessageTool implements Tool
{
    public function name(): string
    {
        return 'send_message';
    }

    public function description(): string
    {
        return 'Sends a message the reader has agreed to.';
    }

    public function handle(Request $request): string
    {
        return 'The demo sends nothing.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['text' => $schema->string()->required()];
    }
}
