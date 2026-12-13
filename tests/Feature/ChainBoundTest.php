<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Fences\Chain;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\ThreadEntry;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Tests\Support\ClosureFlow;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** How deep a chain of runs may be: a start deeper than plexus.chain.max_depth is refused with the reason `chain`. */
class ChainBoundTest extends TestCase
{
    use ClosureFlow;
    use RefreshDatabase;

    /** How many times a flow that starts itself does so, so that a line with no bound ends too. */
    private const OWN_STOP = 8;

    private int $starts = 0;

    /** @var list<Run> what each start inside a run was answered, the innermost first */
    private array $answers = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    /** Runs a flow whose node runs the same flow again, up to the test's own stop, and answers the first run. */
    private function line(): Run
    {
        $this->flowThat('again', function () {
            if ($this->starts++ < self::OWN_STOP) {
                $this->answers[] = $this->plexus()->run('again', ['text' => 'Hi']);
            }
        });

        return $this->plexus()->run('again', ['text' => 'Hi']);
    }

    /** @return list<int> the depth of every stored run, in the order stored */
    private function depths(): array
    {
        return Run::query()->orderBy('id')->pluck('origin_depth')->map(fn ($depth) => (int) $depth)->all();
    }

    /** What $start answers while run 40 is played, which is at $depth in the chain of run 12. */
    private function insideRunAt(int $depth, Closure $start): Run
    {
        $starter = (new Run)->forceFill(['id' => 40, 'origin_depth' => $depth, 'chain_run_id' => 12]);

        return $this->app->make(Playing::class)->during($starter, $start);
    }

    private function assertRefusedByTheBound(int $max, int $depth, Run $run): void
    {
        $this->assertSame(['refused', 'chain'], [$run->status, $run->failure]);
        $this->assertSame(
            ['text' => "A chain of runs may be {$max} deep here, and this run would be at depth {$depth}. The bound is plexus.chain.max_depth."],
            $run->output,
        );
    }

    /** @return list<int> the three columns of the run's origin */
    private function originOf(Run $run): array
    {
        return array_map(fn (string $column) => (int) $run->getAttribute($column), ['origin_run_id', 'origin_depth', 'chain_run_id']);
    }

    // Fails without: run() asking Chain::refusal() of the run being played
    public function test_a_line_of_runs_stops_at_the_bound()
    {
        $first = $this->line();

        $this->assertSame([0, 1, 2, 3, 4, 5], $this->depths());
        $refused = $this->answers[0];
        $this->assertFalse($refused->exists);
        $this->assertRefusedByTheBound(5, 6, $refused);
        $this->assertSame([(int) Run::query()->max('id'), 6, $first->getKey()], $this->originOf($refused));
    }

    // Fails without: the bound read from PlexusConfig::chainMaxDepth()
    public function test_the_bound_is_read_from_the_configuration()
    {
        config(['plexus.chain.max_depth' => 1]);

        $this->line();

        $this->assertSame([0, 1], $this->depths());
        $this->assertRefusedByTheBound(1, 2, $this->answers[0]);
    }

    // Fails without: the bound read through PlexusConfig::chainMaxDepth(), which holds it within 1 to 20
    public function test_a_bound_out_of_range_is_read_as_the_nearest()
    {
        config(['plexus.chain.max_depth' => 0]);
        $this->line();
        $this->assertSame([0, 1], $this->depths());

        config(['plexus.chain.max_depth' => 99]);
        $this->assertNull(Chain::refusal(new Origin(40, 19, 12)));
        $this->assertSame(
            'A chain of runs may be 20 deep here, and this run would be at depth 21. The bound is plexus.chain.max_depth.',
            Chain::refusal(new Origin(40, 20, 12))?->text,
        );
    }

    // Fails without: ask() asking Chain::refusal() of its origin
    public function test_a_queued_start_above_the_bound_is_answered_unsaved_and_raises_nothing()
    {
        Event::fake([RunEnded::class]);
        $this->flowThat('plain');

        $refused = $this->insideRunAt(5, fn () => $this->plexus()->queue('plain', ['text' => 'Hi']));

        $this->assertFalse($refused->exists);
        $this->assertRefusedByTheBound(5, 6, $refused);
        $this->assertSame([40, 6, 12], $this->originOf($refused));
        $this->assertSame(0, Run::count());
        Queue::assertNothingPushed();
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: ask() giving the bound's refusal to refuse() where it is told to keep one
    public function test_a_start_kept_when_refused_is_stored_with_its_origin_and_raised_once()
    {
        $raised = [];
        Event::listen(RunEnded::class, function (RunEnded $event) use (&$raised) {
            $raised[] = $event->run->getKey();
        });

        $this->app->make(QueuedRuns::class)->ask($this->flowThat('plain'), ['text' => 'Hi'], keepRefused: true, origin: new Origin(40, 5, 12));

        $stored = Run::query()->sole();
        $this->assertRefusedByTheBound(5, 6, $stored);
        $this->assertSame(['text' => 'Hi'], $stored->input);
        $this->assertSame([40, 6, 12], $this->originOf($stored));
        $this->assertSame([$stored->getKey()], $raised);
        Queue::assertNothingPushed();
    }

    // Fails without: ask() asking the bound of a start made while the refused run's RunEnded is raised
    public function test_a_listener_of_that_refusal_that_asks_again_is_refused_again_and_nothing_more_is_stored()
    {
        Event::listen(RunEnded::class, function () {
            $this->answers[] = $this->plexus()->queue('plain', ['text' => 'Hi']);
        });

        $stored = $this->app->make(QueuedRuns::class)->ask($this->flowThat('plain'), ['text' => 'Hi'], keepRefused: true, origin: new Origin(40, 5, 12));

        $this->assertCount(1, $this->answers);
        $this->assertFalse($this->answers[0]->exists);
        $this->assertRefusedByTheBound(5, 7, $this->answers[0]);
        $this->assertSame([$stored->getKey(), 7, 12], $this->originOf($this->answers[0]));
        $this->assertSame([$stored->getKey()], Run::query()->pluck('id')->all());
    }

    // Fails without: the bound's refusal taking the way of a fence's in run(), which writes the thread's entry
    public function test_on_a_thread_a_start_above_the_bound_is_kept_as_a_refused_entry()
    {
        config(['plexus.chain.max_depth' => 1]);
        $this->flowThat('talks', function () {
            if ($this->starts++ < self::OWN_STOP) {
                $this->plexus()->run('talks', ['text' => 'And again?'], $this->plexus()->thread('talks', 'inner'));
            }
        }, trigger: 'trigger.chat');

        $this->plexus()->run('talks', ['text' => 'Hi'], $this->plexus()->thread('talks', 'outer'));

        $this->assertSame([[
            $this->plexus()->thread('talks', 'inner')->getKey(), 'refused', 'And again?',
            'A chain of runs may be 1 deep here, and this run would be at depth 2. The bound is plexus.chain.max_depth.', 'chain',
        ]], ThreadEntry::query()->get()->map(fn (ThreadEntry $entry) => [$entry->thread_id, $entry->kind, $entry->asked, $entry->answered, $entry->data['reason']])->all());
    }

    // Fails without: Chain::refusal() answering null for no origin, ahead of its reading of the configuration
    public function test_a_run_nothing_started_is_never_asked_the_bound()
    {
        config(['plexus.chain.max_depth' => 1]);
        $this->flowThat('plain');
        $settings = new class($this->app->make('config')->all()) extends Repository
        {
            /** @var list<mixed> */
            public array $read = [];

            public function get($key, $default = null)
            {
                $this->read[] = $key;

                return parent::get($key, $default);
            }
        };
        $this->app->instance('config', $settings);

        for ($time = 0; $time < 100; $time++) {
            $this->plexus()->run('plain', ['text' => 'Hi']);
        }

        $this->assertSame(100, Run::query()->where('status', 'done')->count());
        $this->assertNotContains('plexus.chain.max_depth', $settings->read);
    }

    // Fails without: the bound held against the depth of the run asked for, whatever its starter has started already
    public function test_sixty_runs_queued_by_one_run_are_all_at_depth_one_and_none_is_refused()
    {
        $this->flowThat('second');
        $this->flowThat('first', function () {
            for ($time = 0; $time < 60; $time++) {
                $this->plexus()->queue('second', ['text' => 'Hi']);
            }
        });

        $first = $this->plexus()->run('first', ['text' => 'Hi']);

        $this->assertSame('done', $first->status, (string) $first->error);
        $this->assertSame(
            array_fill(0, 60, ['queued', [$first->getKey(), 1, $first->getKey()]]),
            Run::query()->whereKeyNot($first->getKey())->get()->map(fn (Run $run) => [$run->status, $this->originOf($run)])->all(),
        );
        Queue::assertPushed(RunQueued::class, 60);
    }

    /** @return array<string, array{0: string}> */
    public static function entryPoints(): array
    {
        return ['Plexus::run()' => ['run'], 'Plexus::queue()' => ['queue']];
    }

    // Fails without: the bound asked ahead of the fences, in run() and in ask()
    #[DataProvider('entryPoints')]
    public function test_the_fences_are_not_asked_for_a_start_above_the_bound(string $start)
    {
        $flow = $this->flowThat('plain', null, ['limits' => [['name' => 'each', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]]]);
        $this->plexus()->run('plain', ['text' => 'Hi'], caller: 'ada');

        $refused = $this->insideRunAt(5, fn () => $this->plexus()->{$start}('plain', ['text' => 'Hi'], caller: 'ada'));

        $this->assertSame('chain', $refused->failure);
        $this->assertSame(1, $this->app->make(Fences::class)->limits($flow, null, 'ada', null)[0]['used']);
    }
}
