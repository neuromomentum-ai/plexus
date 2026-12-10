<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Template;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\History;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Message;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/**
 * The demo's flow `assistant`, which the browser tests of a flow's conversations (resources/dashboard/e2e/
 * conversations.spec.ts) stand on: three conversations, one with runs, the application's entries and a refused turn,
 * one of two runs, and one with no key that was refused alone. Seeded so that the first run listed is still `fenced`'s
 * and no run failed, which other browser tests count on.
 */
class DemoConversationsTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->register(DemoServiceProvider::class);
        $this->seed(DemoSeeder::class);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
    }

    public function test_the_flows_box_counts_three_conversations_two_with_a_refused_turn_newest_first(): void
    {
        $box = $this->getJson('/plexus/api/flows/assistant')->assertOk()->json('threads_box');

        $this->assertSame(3, $box['count']);
        $this->assertSame(2, $box['refused']);
        $this->assertSame(['user-42', 'user-17', null], array_column($box['latest'], 'key'));
        $this->assertSame(DemoSeeder::KEYLESS_THREAD, $box['latest'][2]['id']);
        $this->assertSame(
            [
                ['2026-12-01T14:02:00+00:00', '2026-12-01T14:09:00+00:00', 7, 1, 'And another draft, for a florist?'],
                ['2026-11-30T11:40:00+00:00', '2026-11-30T11:52:00+00:00', 2, 0, 'Thank you, that helps.'],
                ['2026-11-29T22:15:00+00:00', '2026-11-29T22:15:00+00:00', 1, 1, 'What is your budget?'],
            ],
            array_map(fn (array $row) => [$row['began'], $row['last'], $row['turns'], $row['refused'], $row['last_said']], $box['latest']),
        );
    }

    public function test_the_list_filters_by_key_refused_and_day(): void
    {
        $keys = fn (string $query) => array_column($this->getJson('/plexus/api/flows/assistant/threads'.$query)->assertOk()->json('threads'), 'key');

        $this->assertSame(['user-17'], $keys('?key=user-17'));
        $this->assertSame(['user-42', null], $keys('?refused=1'));
        $this->assertSame(['user-42'], $keys('?from=2026-12-01'));
        $this->assertSame(['user-17', null], $keys('?to=2026-11-30'));
        $this->assertSame([], $keys('?key=nobody'));
    }

    public function test_user_42_reads_runs_entries_and_a_refusal_in_order(): void
    {
        $id = $this->getJson('/plexus/api/flows/assistant')->json('threads_box.latest.0.id');
        $answer = $this->getJson('/plexus/api/threads/'.$id)->assertOk();

        $answer->assertJsonPath('thread.runs', 3)
            ->assertJsonPath('thread.refused', 1)
            ->assertJsonPath('thread.entries', 3)
            ->assertJsonPath('thread.cost_usd', '0.018000')
            ->assertJsonPath('earlier', null);
        $turns = $answer->json('turns');
        $this->assertSame(['run', 'ready', 'run', 'sent', 'form', 'run', 'refused'], array_column($turns, 'kind'));
        $this->assertSame(['done', 'done', 'done'], array_column(array_filter($turns, fn (array $turn) => $turn['kind'] === 'run'), 'status'));
        $this->assertSame([1, 'answered', 'draft', 6400, '0.011000'], [$turns[2]['version'], $turns[2]['ended_at'], $turns[2]['tag'], $turns[2]['duration_ms'], $turns[2]['cost_usd']]);
        $this->assertSameStored(['reason' => 'rate', 'period' => null, 'caller' => 'user-42', 'tag' => 'draft'], $turns[6]['data']);
        $this->assertSame('You have asked a lot today. Please try again tomorrow.', $turns[6]['answered']);

        // The entry whose text is long, with a word that has no place to break, and whose data is large.
        $this->assertGreaterThan(1000, mb_strlen($turns[4]['answered']));
        $this->assertStringContainsString(str_repeat('Lengthy', 40), $turns[4]['answered']);
        $this->assertGreaterThan(5000, strlen(json_encode($turns[4]['data'])));
    }

    public function test_no_run_failed_and_the_first_run_listed_is_still_fenceds(): void
    {
        $this->getJson('/plexus/api/runs?status=failed')->assertOk()->assertJsonPath('total', 0);
        $this->assertSame('fenced', $this->getJson('/plexus/api/runs')->json('runs.0.flow.slug'));
    }

    public function test_each_run_written_by_hand_holds_the_steps_the_engine_records_for_its_version(): void
    {
        $runs = $this->seededRuns();
        $this->assertCount(5, $runs);

        foreach ($runs as $run) {
            $asked = $run->input['text'];
            $answered = $run->output['text'];
            $steps = Step::where('run_id', $run->getKey())->orderBy('sequence')->get();

            $this->assertSame(
                [[1, 'start', 'trigger.chat', 'out'], [2, 'reply', 'agent', 'out'], [3, 'answered', 'output', '']],
                $steps->map(fn (Step $step) => [$step->sequence, $step->node_id, $step->type, $step->port])->all(),
            );

            [$trigger, $agent, $output] = $steps->all();
            $began = $run->started_at->toDateTimeString();
            $this->assertNull($trigger->input);
            $this->assertSameStored($run->input, $trigger->output);
            $this->assertNull($trigger->provider);
            $this->assertNull($trigger->model);
            $this->assertSame([0, 0], [$trigger->input_tokens, $trigger->output_tokens]);
            $this->assertNull($trigger->cost_usd);
            // The times below are the ones the seeder chose (the demo's own), not what the engine does.
            $this->assertSame([$began, $began, 0], [$trigger->started_at->toDateTimeString(), $trigger->finished_at->toDateTimeString(), $trigger->duration_ms]);

            $this->assertSameStored(['prompt' => $asked, 'messages' => $this->earlierFor($runs, $run)], $agent->input);
            $this->assertSame([120, 80], [$agent->input_tokens, $agent->output_tokens]);
            $this->assertEquals($run->cost_usd, $agent->cost_usd);
            // The agent step's whole-run time is the seeder's choice too, not the engine's.
            $this->assertSame([$began, $run->finished_at->toDateTimeString(), $run->duration_ms], [$agent->started_at->toDateTimeString(), $agent->finished_at->toDateTimeString(), $agent->duration_ms]);

            $this->assertNull($output->input);
            $this->assertSameStored(['text' => $answered, 'fixed' => false], $output->output);

            // The run's own output: the last step's, with where it ended and the road taken.
            $this->assertSame('answered', $run->output['ended_at']);
            $this->assertFalse($run->output['fixed']);
            $this->assertSameStored([['node' => 'start', 'port' => 'out'], ['node' => 'reply', 'port' => 'out'], ['node' => 'answered', 'port' => '']], $run->output['route']);
        }
    }

    public function test_a_run_the_engine_plays_of_the_same_version_has_the_shape_of_the_hand_written_ones(): void
    {
        $seededRuns = $this->seededRuns();
        $seeded = $seededRuns->first();
        $flow = Flow::where('slug', 'assistant')->firstOrFail();
        $agent = fn (Run $run) => Step::where('run_id', $run->getKey())->where('node_id', 'reply')->firstOrFail();

        $this->app->instance(Caller::class, new FakeCaller(
            new AgentResult('Hello.', null, [], 'stop', new Usage('anthropic', 'demo-model', 12, 6)),
            new AgentResult('Glad it does.', null, [], 'stop', new Usage('anthropic', 'demo-model', 12, 6)),
        ));
        try {
            $thread = Thread::create(['flow_id' => $flow->getKey()]);
            $played = $this->app->make(Plexus::class)->run('assistant', ['text' => 'Hello?'], $thread, $seeded->version);
            $playedSecond = $this->app->make(Plexus::class)->run('assistant', ['text' => 'Thank you, that helps.'], $thread, $seeded->version);
        } finally {
            $this->app->forgetInstance(Caller::class);
        }

        // The version answers with what the model said: a template that read nothing would leave the text empty.
        $this->assertSame(['done', 'Hello.'], [$played->status, $played->output['text']]);
        $this->assertSame(['done', 'Glad it does.'], [$playedSecond->status, $playedSecond->output['text']]);
        $this->assertSame($this->shape($played), $this->shape($seeded));

        // The values the seeder writes literally for a plain text answer are the ones the engine stored.
        $this->assertSame(
            [$agent($played)->output['structured'], $agent($played)->output['tool_calls'], $agent($played)->output['finish']],
            [$agent($seeded)->output['structured'], $agent($seeded)->output['tool_calls'], $agent($seeded)->output['finish']],
        );

        // A second turn on the same thread is given the first's two messages, as the seeded second run of `user-17` is.
        $seededSecond = $seededRuns->where('caller', 'user-17')->values()->get(1);
        $this->assertSameStored(
            [['role' => 'user', 'text' => 'Hello?'], ['role' => 'assistant', 'text' => 'Hello.']],
            $agent($playedSecond)->input['messages'],
        );
        $this->assertSameStored($this->earlierFor($seededRuns, $seededSecond), $agent($seededSecond)->input['messages']);
        $this->assertNotSame([], $agent($seededSecond)->input['messages']);
        $this->assertSame($this->shape($playedSecond), $this->shape($seededSecond));

        // The message rows agree: per row its role, which run of the thread left it, and whether it holds tool calls.
        $rows = function (string $threadId) {
            $runIds = Run::where('thread_id', $threadId)->orderBy('id')->pluck('id')->all();

            return Message::where('thread_id', $threadId)->orderBy('id')->get()->map(fn (Message $message) => [
                $message->role, array_search($message->run_id, $runIds, true), $message->tool_calls === null,
            ])->all();
        };
        $this->assertCount(4, $rows($thread->getKey()));
        $this->assertSame($rows($thread->getKey()), $rows($seededSecond->thread_id));
    }

    /**
     * A node's output is read at `nodes.<id>`: a path that begins at a node's own id reads nothing and renders empty.
     * The versions' graphs are read as the stored arrays, not through Version::graph(): that needs every node type
     * registered, which the version of `stored` (written as rows from another application) does not have.
     */
    public function test_no_template_of_a_seeded_version_begins_at_a_nodes_id(): void
    {
        $seen = [];
        foreach (Version::with('flow')->get() as $version) {
            $nodes = $version->graph['nodes'] ?? [];
            $ids = array_column($nodes, 'id');
            $strings = [];
            array_walk_recursive($nodes, function ($value, $key) use (&$strings) {
                if (is_string($value) && $key !== 'id') {
                    $strings[] = $value;
                }
            });
            foreach ($strings as $string) {
                foreach (Template::paths($string) as $path) {
                    $seen[] = $version->flow->slug.': '.$path;
                    $this->assertNotContains(explode('.', $path)[0], $ids, "{$version->flow->slug}: {$path} begins at a node's id; it should read nodes.{$path}");
                }
            }
        }

        $this->assertNotEmpty($seen);
        $this->assertContains('assistant: nodes.reply.text', $seen);
        $this->assertContains('checked: nodes.draft.text', $seen);
    }

    public function test_the_threads_hold_the_messages_their_runs_left(): void
    {
        $thread = fn (string $key) => Thread::where('thread_key', $key)->firstOrFail();
        $said = fn (array $pairs) => array_map(fn (array $pair) => ['role' => $pair[0], 'text' => $pair[1]], $pairs);

        $this->assertSame($said([
            ['user', 'What does it cost to build a flow like yours?'],
            ['assistant', 'It depends on how many steps it takes. A small one starts at a few hundred euros; tell me what it should do and I can say more.'],
            ['user', 'Can you write me a draft offer for a shop assistant?'],
            ['assistant', 'Here is a draft. Before I send anything, give me your name and e-mail on the card below.'],
            ['user', 'Can it be shorter?'],
            ['assistant', 'Yes: three lines, the hours and the pay.'],
        ]), History::thread($thread('user-42')));
        $this->assertSame($said([
            ['user', 'Can you show me an example?'],
            ['assistant', 'Here is one: a flow that answers questions about opening hours.'],
            ['user', 'Thank you, that helps.'],
            ['assistant', 'Glad it does.'],
        ]), History::thread($thread('user-17')));
        $this->assertSame([], History::thread(Thread::findOrFail(DemoSeeder::KEYLESS_THREAD)));

        // Each message holds the run that left it: the user's and the assistant's of one run, in that order.
        foreach (Run::whereNotNull('thread_id')->whereHas('flow', fn ($query) => $query->where('slug', 'assistant'))->orderBy('id')->get() as $run) {
            $this->assertSame(['user', 'assistant'], Message::where('run_id', $run->getKey())->orderBy('id')->pluck('role')->all());
        }
        $this->assertSame(0, Message::whereNull('run_id')->count());
    }

    /** @return Collection<int, Run> the five runs of `assistant` in id order */
    private function seededRuns(): Collection
    {
        return Run::whereHas('flow', fn ($query) => $query->where('slug', 'assistant'))->orderBy('id')->get();
    }

    /** @return list<array{role: string, text: string}> what the runs before this one on its thread asked and answered */
    private function earlierFor(Collection $runs, Run $run): array
    {
        $pairs = [];
        foreach ($runs->where('thread_id', $run->thread_id)->where('id', '<', $run->getKey()) as $before) {
            $pairs[] = ['role' => 'user', 'text' => $before->input['text']];
            $pairs[] = ['role' => 'assistant', 'text' => $before->output['text']];
        }

        return $pairs;
    }

    /** @return array{0: list<array<int, mixed>>, 1: list<string>} each step's place, kind and the keys it holds, and the run's output's keys */
    private function shape(Run $run): array
    {
        $keys = function (?array $value): ?array {
            if ($value === null) {
                return null;
            }
            $keys = array_keys($value);
            sort($keys);

            return $keys;
        };

        return [
            Step::where('run_id', $run->getKey())->orderBy('sequence')->get()->map(fn (Step $step) => [
                $step->sequence, $step->node_id, $step->type, $step->port,
                $keys($step->input), $keys($step->output),
            ])->all(),
            $keys($run->output),
        ];
    }
}
