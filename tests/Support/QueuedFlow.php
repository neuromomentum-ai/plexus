<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Closure;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;

/** The flow `decide` with its one version active and its agent on the priced model m1, and rows that wait for a job. */
trait QueuedFlow
{
    private Version $version;

    private Flow $flow;

    private function decide(array $settings = []): void
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][1]['config']['model'] = 'm1';
        $this->version = $this->app->make(Plexus::class)->import($file);
        $this->version->flow->update(['settings' => $settings, 'active_version_id' => $this->version->getKey()]);
        $this->flow = $this->version->flow->fresh();
    }

    /** A stored row as an asking leaves it: queued now, its start the asking time. */
    private function queued(array $attributes = []): Run
    {
        return Run::create($attributes + [
            'flow_id' => $this->flow->getKey(), 'version_id' => $this->version->getKey(), 'triggered_by' => 'manual',
            'status' => 'queued', 'input' => ['text' => 'Hi'], 'queued_at' => now(), 'started_at' => now(),
        ]);
    }

    private function answer(string $text): AgentResult
    {
        return new AgentResult('', ['kind' => 'answer', 'lang' => 'en', 'text' => $text], [], 'stop', new Usage('anthropic', 'm1', 1, 1));
    }

    private function fake(AgentResult|Closure ...$results): FakeCaller
    {
        $fake = new FakeCaller(...$results);
        $this->app->instance(Caller::class, $fake);

        return $fake;
    }
}
