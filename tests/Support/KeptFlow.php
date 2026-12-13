<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;

/** The chat flow `kept`, whose agent has a tool, a skill and a schema. */
trait KeptFlow
{
    /** The flow's one version, not active: `start` (trigger.chat) → `answer` (an agent). */
    private function kept(): Version
    {
        $this->app->make(Registry::class)->tool('quiet', fn () => new class implements Tool
        {
            public function description(): string
            {
                return 'Takes no arguments.';
            }

            public function handle(Request $request): string
            {
                return 'ok';
            }

            public function schema(JsonSchema $schema): array
            {
                return [];
            }
        });

        return $this->app->make(Plexus::class)->import([
            'plexus' => 1,
            'flow' => ['slug' => 'kept', 'name' => 'Kept'],
            'version' => [
                'graph' => [
                    'schema' => 1,
                    'nodes' => [
                        ['id' => 'start', 'type' => 'trigger.chat'],
                        ['id' => 'answer', 'type' => 'agent', 'config' => [
                            'instructions' => 'Be brief.', 'max_steps' => 3, 'tools' => ['quiet'], 'skills' => ['draft-message'],
                            'output' => ['type' => 'object', 'properties' => ['score' => ['type' => 'number']]],
                        ]],
                    ],
                    'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'answer']],
                ],
                'skills' => ['draft-message' => ['description' => 'Draft a message to a customer.', 'instructions' => 'Write it short and kind.', 'tools' => []]],
            ],
        ]);
    }
}
