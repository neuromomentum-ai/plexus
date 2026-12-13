<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\History;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Message;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ClosureFlow;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\HookedFlow;
use NeuroMomentum\Plexus\Tests\Support\KeptFlow;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutChainMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** What a run stores of the run that started it: its id, the depth and the chain; null, 0 and null when none did. */
class ChainOriginTest extends TestCase
{
    use ClosureFlow;
    use HookedFlow;
    use KeptFlow;
    use RefreshDatabase;
    use ScheduledFlow;
    use WaitingFlow;
    use WithoutChainMigration;

    private const ONE_AN_HOUR = ['limits' => [['name' => 'each', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]]];

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('plexus.hooks', ['path' => 'hooks']);
        $app['config']->set('plexus.queue.connection', 'database');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('runPlexus', fn (?Authenticatable $user) => true);
    }

    /** The chat flow `kept` with its version active; it answers these texts. */
    private function chats(string ...$answers): void
    {
        $version = $this->kept();
        $version->flow->update(['active_version_id' => $version->getKey()]);
        $this->fake(...array_map(fn (string $text) => new AgentResult($text, ['score' => 1.0], [
            ['name' => 'LoadSkill', 'arguments' => ['name' => 'draft-message'], 'result' => 'Loaded the skill "draft-message".'],
            ['name' => 'quiet', 'arguments' => [], 'result' => 'ok'],
        ], 'stop', new Usage('anthropic', 'm1', 10, 5)), $answers));
    }

    private function runOf(string $slug): Run
    {
        return Run::query()->where('flow_id', Flow::query()->where('slug', $slug)->value('id'))->sole();
    }

    private function played(Run $run): void
    {
        $this->app->call([new RunQueued($run->getKey(), 270, time()), 'handle']);
    }

    /** Whether the stored row of $run says it was started by $starter, at $depth, in the chain of $first. */
    private function assertStartedBy(Run $starter, int $depth, Run $first, Run $run): void
    {
        $this->assertSame([$starter->getKey(), $depth, $first->getKey()], $this->originOf($run->fresh()));
    }

    /** @return array{0: ?int, 1: ?int, 2: ?int} the three columns as the row holds them, each number as an int */
    private function originOf(Run $run): array
    {
        return array_map(
            fn (string $column) => ($value = $run->getRawOriginal($column)) === null ? null : (int) $value,
            ['origin_run_id', 'origin_depth', 'chain_run_id'],
        );
    }

    // Fails without: run() giving the interpreter the columns of the run being played
    public function test_a_run_a_node_starts_at_once_holds_its_starter()
    {
        $this->flowThat('second');
        $this->flowThat('first', fn () => $this->plexus()->run('second', ['text' => 'Hi']));

        $first = $this->plexus()->run('first', ['text' => 'Hi']);

        $this->assertSame('done', $first->status, (string) $first->error);
        $this->assertStartedBy($first, 1, $first, $this->runOf('second'));
    }

    // Fails without: the origin read from the innermost run, with its own depth and its own chain
    public function test_the_run_that_one_starts_is_at_depth_two_in_the_first_runs_chain()
    {
        $this->flowThat('third');
        $this->flowThat('second', fn () => $this->plexus()->run('third', ['text' => 'Hi']));
        $this->flowThat('first', fn () => $this->plexus()->run('second', ['text' => 'Hi']));

        $first = $this->plexus()->run('first', ['text' => 'Hi']);

        $this->assertStartedBy($this->runOf('second'), 2, $first, $this->runOf('third'));
    }

    // Fails without: queue() passing the origin to ask(), and ask() storing it on the row it queues
    public function test_a_run_a_node_queues_holds_its_starter_before_it_is_played()
    {
        $this->flowThat('second');
        $this->flowThat('first', fn () => $this->plexus()->queue('second', ['text' => 'Hi']));

        $first = $this->plexus()->run('first', ['text' => 'Hi']);

        $second = $this->runOf('second');
        $this->assertSame('queued', $second->status);
        $this->assertStartedBy($first, 1, $first, $second);
    }

    // Fails without: the depth and the chain stored on the queued row, which its job reads when it plays it
    public function test_what_a_queued_run_starts_when_it_is_played_goes_on_in_its_chain()
    {
        $this->flowThat('third');
        $this->flowThat('second', fn () => $this->plexus()->run('third', ['text' => 'Hi']));
        $this->flowThat('first', fn () => $this->plexus()->queue('second', ['text' => 'Hi']));
        $first = $this->plexus()->run('first', ['text' => 'Hi']);
        $second = $this->runOf('second');

        $this->played($second);

        $this->assertSame('done', $second->fresh()->status);
        $this->assertStartedBy($second, 2, $first, $this->runOf('third'));
    }

    // Fails without: run() giving the interpreter the columns of the run being played, one taken on after a wait too
    public function test_what_a_resumed_run_starts_holds_it_as_the_starter()
    {
        $this->flowThat('second');
        $this->waits();
        $this->app->make(Registry::class)->node(new ClosureNode('publish', function () {
            $this->plexus()->run('second', ['text' => 'Hi']);

            return new Outcome('out', ['text' => 'Published.']);
        }));
        $run = $this->plexus()->run('waits', ['text' => 'Hi', 'n' => 1.0]);
        $wait = $this->waitOf($run);
        $this->answeredByHand($wait);

        $this->app->call([new ResumeRun($wait->getKey(), 270), 'handle']);

        $this->assertSame('done', $run->fresh()->status);
        $this->assertStartedBy($run, 1, $run, $this->runOf('second'));
    }

    /** @return array<string, array{0: string}> */
    public static function startsNoRunMade(): array
    {
        return [
            'Plexus::run()' => ['run'],
            'Plexus::queue()' => ['queue'],
            'a chat turn' => ['chat'],
            'the dashboard\'s Run now' => ['now'],
            'a schedule\'s firing' => ['schedule'],
            'a webhook\'s call' => ['webhook'],
        ];
    }

    // Fails without: a start no run made given no starter's columns, in run() and in ask()
    #[DataProvider('startsNoRunMade')]
    public function test_a_run_nothing_started_holds_no_origin(string $start)
    {
        match ($start) {
            'run' => $this->plexus()->run($this->flowThat('plain')->slug, ['text' => 'Hi']),
            'queue' => $this->plexus()->queue($this->flowThat('plain')->slug, ['text' => 'Hi']),
            'chat' => $this->turn(),
            'now' => $this->pressed(),
            'schedule' => $this->ticked(),
            'webhook' => $this->called(),
        };

        $this->assertSame([null, 0, null], $this->originOf(Run::query()->sole()));
    }

    private function turn(): void
    {
        $this->chats('Hello.');
        $this->plexus()->run('kept', ['text' => 'Hi'], $this->plexus()->thread('kept', 'a'));
    }

    private function pressed(): void
    {
        $this->flowThat('plain');
        $this->postJson('/plexus/api/flows/plain/runs', ['input' => ['text' => 'Hi']])->assertStatus(202);
    }

    private function ticked(): void
    {
        $this->scheduled([$this->entry('every-minute', '* * * * *')]);
        $this->tick('2026-12-07 06:00:00');
    }

    private function called(): void
    {
        $this->hooked();
        $this->hook('decide', $this->token()[1])->assertStatus(202);
    }

    // Fails without: ask() passing the origin on to refuse(), and refuse() storing it
    public function test_a_refused_start_inside_a_run_holds_its_starter()
    {
        $second = $this->flowThat('second', null, self::ONE_AN_HOUR);
        $asked = [];
        $this->flowThat('first', function () use ($second, &$asked) {
            $origin = $this->app->make(Playing::class)->origin();
            foreach ([1, 2] as $time) {
                $asked[$time] = $this->app->make(QueuedRuns::class)->ask($second, ['text' => 'Hi'], caller: 'ada', keepRefused: true, origin: $origin);
            }
        });

        $first = $this->plexus()->run('first', ['text' => 'Hi']);

        $this->assertSame('done', $first->status, (string) $first->error);
        $this->assertSame(['queued', 'refused'], [$asked[1]->status, $asked[2]->fresh()->status]);
        $this->assertStartedBy($first, 1, $first, $asked[2]);
    }

    /** @return array<string, array{0: string}> */
    public static function entryPoints(): array
    {
        return ['Plexus::run()' => ['run'], 'Plexus::queue()' => ['queue']];
    }

    // Fails without: the columns on the refused run that run() and ask() answer unsaved
    #[DataProvider('entryPoints')]
    public function test_a_refused_start_that_is_not_stored_is_answered_with_its_starter(string $start)
    {
        $this->flowThat('second', null, self::ONE_AN_HOUR);
        $refused = null;
        $this->flowThat('first', function () use ($start, &$refused) {
            $this->plexus()->{$start}('second', ['text' => 'Hi'], caller: 'ada');
            $refused = $this->plexus()->{$start}('second', ['text' => 'Hi'], caller: 'ada');
        });

        $first = $this->plexus()->run('first', ['text' => 'Hi']);

        $this->assertSame('done', $first->status, (string) $first->error);
        $this->assertSame([false, 'refused', 'rate'], [$refused->exists, $refused->status, $refused->failure]);
        $this->assertSame(
            [$first->getKey(), 1, $first->getKey()],
            [$refused->origin_run_id, $refused->origin_depth, $refused->chain_run_id],
        );
    }

    // Fails without: Listener::migrated() asked only once an origin is there, and no column named where none is
    public function test_a_chat_turn_that_nothing_started_makes_no_statement_on_the_new_tables_and_none_on_the_schema()
    {
        $this->chats('First.', 'Second.');
        $thread = $this->plexus()->thread('kept', 'a');
        // The first turn asks the schema once for the tables the package remembers; of this one nothing is remembered.
        $this->plexus()->run('kept', ['text' => 'Hi'], $thread);
        $this->forgetTheListenersTableSeen();
        $sent = [];
        DB::listen(function ($query) use (&$sent) {
            $sent[] = $query->sql;
        });

        $run = $this->plexus()->run('kept', ['text' => 'And now?'], $thread);

        $this->assertSame('done', $run->status, (string) $run->error);
        $this->assertNotEmpty(preg_grep('/^insert into .plexus_runs/', $sent));
        // What each database's grammar asks of the schema names one of these; PostgreSQL's a table of pg_catalog.
        $this->assertSame([], array_values(preg_grep('/plexus_listeners|plexus_firings|information_schema|sqlite_master|pg_catalog|pg_class/', $sent)));
        $this->assertSame([], array_values(preg_grep('/origin_run_id|origin_depth|chain_run_id/', $sent)));
    }

    // Fails without: Listener::migrated() asked of an origin before it is stored
    public function test_without_the_migration_a_run_started_inside_a_run_plays_and_stores_no_origin()
    {
        Exceptions::fake();

        $seen = $this->withoutChainMigration(function () {
            $this->flowThat('second');
            $this->flowThat('third');
            $this->flowThat('first', function () {
                $this->plexus()->run('second', ['text' => 'Hi']);
                $this->plexus()->queue('third', ['text' => 'Hi']);
            });
            $first = $this->plexus()->run('first', ['text' => 'Hi']);
            [$second, $third] = [$this->runOf('second'), $this->runOf('third')];

            return [
                [$first->status, $second->status, $third->status],
                [$this->originOf($second), $this->originOf($third)],
                array_key_exists('chain_run_id', $second->getAttributes()),
            ];
        });

        $this->assertSame([['done', 'done', 'queued'], [[null, 0, null], [null, 0, null]], false], $seen);
        Exceptions::assertNothingReported();
    }

    // Fails without: no column added to the row run() stores where the origin is null
    public function test_without_the_migration_a_chat_turn_plays_as_before()
    {
        Exceptions::fake();

        $seen = $this->withoutChainMigration(function () {
            $this->chats('Hello.');
            $thread = $this->plexus()->thread('kept', 'a');
            $run = $this->plexus()->run('kept', ['text' => 'Hi'], $thread);

            return [
                $run->fresh()->status,
                $run->output['text'],
                Message::query()->where('thread_id', $thread->getKey())->orderBy('id')->get()->map(fn (Message $message) => [$message->role, $message->text])->all(),
                array_map(fn (array $entry) => [$entry['kind'], $entry['asked'], $entry['answered']], History::record($thread)),
            ];
        });

        $this->assertSame(['done', 'Hello.', [['user', 'Hi'], ['assistant', 'Hello.']], [['run', 'Hi', 'Hello.']]], $seen);
        Exceptions::assertNothingReported();
    }

    // Fails without: no column added to the row ask() stores where the origin is null
    public function test_without_the_migration_a_queued_run_is_stored_and_played()
    {
        Exceptions::fake();

        $seen = $this->withoutChainMigration(function () {
            $this->flowThat('plain');
            $run = $this->plexus()->queue('plain', ['text' => 'Hi']);
            $stored = $run->fresh()->status;
            $this->played($run);

            return [$stored, $run->fresh()->status, $run->fresh()->output['text']];
        });

        $this->assertSame(['queued', 'done', 'Done.'], $seen);
        Exceptions::assertNothingReported();
    }
}
