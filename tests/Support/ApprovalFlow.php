<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;

/** The flows `later` and `news`, which wait at a built-in node, and the helpers of WaitingFlow to answer and take it on. */
trait ApprovalFlow
{
    use WaitingFlow;

    /** The flow `later` with its one version active: `start` (trigger.manual) → `wait` (a delay with this config) → `done` (output). */
    private function later(array $delay = ['for' => '2 hours']): Version
    {
        config(['plexus.queue.connection' => 'database']);

        $this->version = $this->app->make(Plexus::class)->import([
            'plexus' => 1,
            'flow' => ['slug' => 'later', 'name' => 'Later'],
            'version' => ['note' => 'Waits, then answers.', 'graph' => [
                'schema' => 1,
                'nodes' => [
                    ['id' => 'start', 'type' => 'trigger.manual'],
                    ['id' => 'wait', 'type' => 'delay', 'config' => $delay],
                    ['id' => 'done', 'type' => 'output', 'config' => ['text' => 'Done.']],
                ],
                'edges' => [
                    ['from' => 'start', 'port' => 'out', 'to' => 'wait'],
                    ['from' => 'wait', 'port' => 'out', 'to' => 'done'],
                ],
            ]],
        ]);
        $this->version->flow->update(['active_version_id' => $this->version->getKey()]);
        $this->flow = $this->version->flow->fresh();

        return $this->version;
    }

    /**
     * The flow `news` with its one version active: `start` → `draft` (an agent on m1) → `review` (an approval of
     * the question `Publish this?` showing the draft, with $review); `review.yes` → `published`, `.no` → `draft`,
     * `.none` → `unanswered`, `.exhausted` → `dropped`.
     */
    private function news(array $review = [], array $settings = []): Version
    {
        config(['plexus.queue.connection' => 'database', 'plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);

        $this->version = $this->app->make(Plexus::class)->import([
            'plexus' => 1,
            'flow' => ['slug' => 'news', 'name' => 'News'],
            'version' => ['note' => 'Drafts, then asks.', 'graph' => [
                'schema' => 1,
                'nodes' => [
                    ['id' => 'start', 'type' => 'trigger.manual'],
                    ['id' => 'draft', 'type' => 'agent', 'config' => ['model' => 'm1', 'instructions' => 'Write the news item.']],
                    ['id' => 'review', 'type' => 'approval', 'config' => $review + ['question' => 'Publish this?', 'show' => '{{ nodes.draft.text }}', 'feedback_for' => 'draft']],
                    ['id' => 'published', 'type' => 'output', 'config' => ['text' => 'Published.']],
                    ['id' => 'unanswered', 'type' => 'output', 'config' => ['text' => 'Not answered.']],
                    ['id' => 'dropped', 'type' => 'output', 'config' => ['text' => 'Dropped.']],
                ],
                'edges' => [
                    ['from' => 'start', 'port' => 'out', 'to' => 'draft'],
                    ['from' => 'draft', 'port' => 'out', 'to' => 'review'],
                    ['from' => 'review', 'port' => 'yes', 'to' => 'published'],
                    ['from' => 'review', 'port' => 'no', 'to' => 'draft'],
                    ['from' => 'review', 'port' => 'none', 'to' => 'unanswered'],
                    ['from' => 'review', 'port' => 'exhausted', 'to' => 'dropped'],
                ],
            ]],
        ]);
        $this->version->flow->update(['settings' => $settings, 'active_version_id' => $this->version->getKey()]);
        $this->flow = $this->version->flow->fresh();

        return $this->version;
    }

    /** A plain answer of the agent on m1. */
    private function drafted(string $text): AgentResult
    {
        return new AgentResult($text, null, [], 'stop', new Usage('anthropic', 'm1', 1, 1));
    }
}
