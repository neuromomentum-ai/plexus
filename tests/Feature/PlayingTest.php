<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Events\RunWaiting;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Queued\WaitingRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The runs this process is playing: set for every play and every raising of a run's event, and gone after it. */
class PlayingTest extends TestCase
{
    use RefreshDatabase;
    use WaitingFlow;

    /** @var list<?Origin> what the node `see` read, one reading for each time it was played */
    private array $seen = [];

    /** @var list<bool> what the node `see` read of evaluating() */
    private array $evaluating = [];

    protected function setUp(): void
    {
        parent::setUp();
        $registry = $this->app->make(Registry::class);
        $registry->node(new ClosureNode('see', function () {
            $this->seen[] = $this->playing()->origin();
            $this->evaluating[] = $this->playing()->evaluating();

            return new Outcome('out', ['text' => 'Seen.']);
        }));
        $registry->node(new ClosureNode('boom', fn () => throw new \RuntimeException('no')));
        $registry->node(new ClosureNode('nest', fn () => new Outcome('out', ['text' => $this->app->make(Plexus::class)->run('inner', ['text' => 'Hi'])->status])));
    }

    private function playing(): Playing
    {
        return $this->app->make(Playing::class);
    }

    /** The active version of the flow $slug: `start` (trigger.manual), then a node of each type in $types, in order. */
    private function flowOf(string $slug, string ...$types): Version
    {
        $nodes = [['id' => 'start', 'type' => 'trigger.manual']];
        $edges = [];
        $previous = 'start';
        foreach ($types as $index => $type) {
            $nodes[] = ['id' => "n{$index}", 'type' => $type];
            $edges[] = ['from' => $previous, 'port' => 'out', 'to' => "n{$index}"];
            $previous = "n{$index}";
        }

        $graph = Graph::fromArray(['schema' => 1, 'nodes' => $nodes, 'edges' => $edges], $this->app->make(Registry::class));
        $version = Version::draft(Flow::create(['slug' => $slug, 'name' => ucfirst($slug)]), $graph);
        $version->flow->update(['active_version_id' => $version->getKey()]);
        $this->version = $version;
        $this->flow = $version->flow->fresh();

        return $version;
    }

    private function played(Run $run, ?int $asked = null): void
    {
        $this->app->call([new RunQueued($run->getKey(), 270, $asked ?? time()), 'handle']);
    }

    /** Whether $origin is $run at the head of its own chain. */
    private function assertOriginIs(Run $run, ?Origin $origin): void
    {
        $this->assertNotNull($origin);
        $this->assertSame([$run->getKey(), 0, $run->getKey()], [$origin->run, $origin->depth, $origin->chain]);
    }

    // Fails without: execute() played inside during()
    public function test_a_node_of_a_run_played_at_once_sees_that_run_as_the_origin()
    {
        $this->flowOf('plain', 'see');

        $run = $this->app->make(Plexus::class)->run('plain', ['text' => 'Hi']);

        $this->assertSame('done', $run->status, (string) $run->error);
        $this->assertCount(1, $this->seen);
        $this->assertOriginIs($run, $this->seen[0]);
    }

    // Fails without: the note taken away when the play ends
    public function test_nothing_is_being_played_after_the_run_ends()
    {
        $this->flowOf('plain', 'see');

        $this->app->make(Plexus::class)->run('plain', ['text' => 'Hi']);

        $this->assertNull($this->playing()->origin());
        $this->assertFalse($this->playing()->evaluating());
    }

    // Fails without: play() going through execute() inside during()
    public function test_a_node_of_a_queued_run_sees_that_run()
    {
        $this->flowOf('plain', 'see');
        $row = $this->queued();

        $this->played($row);

        $this->assertSame('done', $row->fresh()->status);
        $this->assertCount(1, $this->seen);
        $this->assertOriginIs($row, $this->seen[0]);
        $this->assertNull($this->playing()->origin());
    }

    // Fails without: resume() played inside during()
    public function test_a_node_of_a_resumed_run_sees_that_run()
    {
        $this->waits();
        $this->app->make(Registry::class)->node(new ClosureNode('publish', function () {
            $this->seen[] = $this->playing()->origin();

            return new Outcome('out', ['text' => 'Published.']);
        }));
        $run = $this->app->make(Plexus::class)->run('waits', ['text' => 'Hi', 'n' => 1.0]);
        $wait = $this->waitOf($run);
        $this->answeredByHand($wait);

        $this->app->call([new ResumeRun($wait->getKey(), 270), 'handle']);

        $this->assertSame('done', $run->fresh()->status);
        $this->assertCount(1, $this->seen);
        $this->assertOriginIs($run, $this->seen[0]);
        $this->assertNull($this->playing()->origin());
    }

    // Fails without: evaluating() reading the kind of start of the runs being played
    public function test_a_node_of_an_evaluations_run_sees_that_run_and_evaluating_is_true()
    {
        $version = $this->flowOf('plain', 'see');

        $evaluated = $this->app->make(Interpreter::class)->run($version, ['text' => 'Hi'], null, StartedBy::EVALUATION);
        $byHand = $this->app->make(Interpreter::class)->run($version, ['text' => 'Hi']);

        $this->assertOriginIs($evaluated, $this->seen[0]);
        $this->assertOriginIs($byHand, $this->seen[1]);
        $this->assertSame([true, false], $this->evaluating);
        $this->assertFalse($this->playing()->evaluating());
    }

    // Fails without: a stack of runs, the innermost last and taken away first
    public function test_a_run_played_inside_a_run_is_the_innermost_and_the_outer_one_is_back_after_it()
    {
        $this->flowOf('inner', 'see');
        $this->flowOf('outer', 'nest', 'see');

        $outer = $this->app->make(Plexus::class)->run('outer', ['text' => 'Hi']);

        $this->assertSame('done', $outer->status, (string) $outer->error);
        $inner = Run::query()->where('flow_id', Flow::query()->where('slug', 'inner')->value('id'))->sole();
        $this->assertCount(2, $this->seen);
        $this->assertSame([$inner->getKey(), 1, $outer->getKey()], [$this->seen[0]->run, $this->seen[0]->depth, $this->seen[0]->chain]);
        $this->assertOriginIs($outer, $this->seen[1]);
        $this->assertNull($this->playing()->origin());
    }

    // Fails without: the note taken away when a play fails at a node
    public function test_a_node_that_throws_leaves_nothing_being_played()
    {
        $this->flowOf('plain', 'boom');

        $run = $this->app->make(Plexus::class)->run('plain', ['text' => 'Hi']);

        $this->assertSame('failed', $run->status);
        $this->assertNull($this->playing()->origin());
    }

    // Fails without: the note taken away in a finally, however the play ends
    public function test_a_play_whose_ending_cannot_be_written_leaves_nothing_being_played()
    {
        $this->flowOf('plain', 'see');
        Run::updating(fn () => throw new \RuntimeException('The disk is full.'));

        try {
            $this->app->make(Plexus::class)->run('plain', ['text' => 'Hi']);
            $this->fail('The write that cannot be done did not come out.');
        } catch (\RuntimeException $error) {
            $this->assertSame('The disk is full.', $error->getMessage());
        }

        $this->assertCount(1, $this->seen);
        $this->assertNull($this->playing()->origin());
    }

    // Fails without: the note taken away when a job's play ends, so a worker carries no run to its next job
    public function test_two_jobs_played_in_one_process_do_not_share_a_run()
    {
        $this->flowOf('failing', 'boom');
        $first = $this->queued();
        $this->flowOf('plain', 'see');
        $second = $this->queued();

        $this->played($first);
        $this->played($second);

        $this->assertSame(['failed', 'done'], [$first->fresh()->status, $second->fresh()->status]);
        $this->assertCount(1, $this->seen);
        $this->assertOriginIs($second, $this->seen[0]);
        $this->assertNull($this->playing()->origin());
    }

    // Fails without: the note taken away in a finally where a listener of the run's ending throws
    public function test_a_listener_of_a_runs_ending_that_throws_leaves_nothing_being_played()
    {
        $this->flowOf('plain', 'see');
        $first = $this->queued();
        Event::listen(RunEnded::class, fn () => throw new \RuntimeException('The listener is broken.'));

        try {
            $this->played($first);
            $this->fail('What the listener threw did not come out.');
        } catch (\RuntimeException $error) {
            $this->assertSame('The listener is broken.', $error->getMessage());
        }

        $this->assertNull($this->playing()->origin());
        $this->assertFalse($this->playing()->evaluating());
        $second = $this->app->make(Plexus::class)->run('plain', ['text' => 'Hi']);
        $this->assertCount(2, $this->seen);
        $this->assertOriginIs($second, $this->seen[1]);
    }

    /** @return array<string, array{0: string}> */
    public static function endings(): array
    {
        return [
            'a queued run that ends done' => ['done'],
            'a stored refusal' => ['refused'],
            'a queued run that expires' => ['expired'],
            'a resumed run that ends' => ['resumed'],
            'a stopped waiting run' => ['stopped'],
            'a run plexus:prune closes as abandoned' => ['abandoned'],
        ];
    }

    // Fails without: each raising of RunEnded inside during() of the event's run
    #[DataProvider('endings')]
    public function test_a_listener_of_a_runs_ending_sees_the_ended_run(string $ending)
    {
        $heard = [];
        Event::listen(RunEnded::class, function (RunEnded $event) use (&$heard) {
            $heard[] = [$event->run->getKey(), $this->playing()->origin()?->run];
        });

        $run = $this->ended($ending);

        $this->assertSame([[$run->getKey(), $run->getKey()]], $heard);
        $this->assertNull($this->playing()->origin());
    }

    /** Ends a run as $ending says and answers it. */
    private function ended(string $ending): Run
    {
        if (in_array($ending, ['resumed', 'stopped'], true)) {
            $this->waits();
            $run = $this->app->make(Plexus::class)->run('waits', ['text' => 'Hi', 'n' => 1.0]);
            $wait = $this->waitOf($run);
            if ($ending === 'stopped') {
                $this->app->make(WaitingRuns::class)->stop($run, 'ada');

                return $run;
            }
            $this->answeredByHand($wait);
            $this->app->call([new ResumeRun($wait->getKey(), 270), 'handle']);

            return $run;
        }

        $this->flowOf('plain', 'see');

        return match ($ending) {
            'done' => tap($this->queued(), fn (Run $row) => $this->played($row)),
            'refused' => $this->app->make(QueuedRuns::class)->refuse($this->flow, $this->version, ['text' => 'Hi'], StartedBy::SCHEDULE, null, null, null, new Refusal('overlap', '')),
            'expired' => tap($this->queued(), fn (Run $row) => $this->played($row, time() - 16 * 60)),
            'abandoned' => tap($this->queued(['status' => 'running', 'started_at' => now()->subMinutes(16)]), fn () => $this->artisan('plexus:prune')->assertExitCode(0)),
        };
    }

    // Fails without: the wait raised while its run is played (wait() is reached inside execute()'s during())
    public function test_a_listener_of_a_run_that_waits_sees_that_run()
    {
        $this->waits();
        $heard = [];
        Event::listen(RunWaiting::class, function (RunWaiting $event) use (&$heard) {
            $heard[] = [$event->run->getKey(), $this->playing()->origin()?->run];
        });

        $run = $this->app->make(Plexus::class)->run('waits', ['text' => 'Hi', 'n' => 1.0]);

        $this->assertSame([[$run->getKey(), $run->getKey()]], $heard);
        $this->assertNull($this->playing()->origin());
    }

    // Fails without: the closure given to afterCommit in wait() raising the event inside during()
    public function test_a_wait_raised_at_the_commit_of_the_hosts_transaction_still_sees_its_run()
    {
        $this->waits();
        $heard = [];
        Event::listen(RunWaiting::class, function (RunWaiting $event) use (&$heard) {
            $heard[] = [$event->run->getKey(), $this->playing()->origin()?->run];
        });

        $run = DB::connection(config('plexus.connection'))->transaction(function () use (&$heard) {
            $run = $this->app->make(Plexus::class)->run('waits', ['text' => 'Hi', 'n' => 1.0]);
            $this->assertSame([], $heard, 'The wait was raised before the commit.');

            return $run;
        });

        $this->assertSame('waiting', $run->status);
        $this->assertSame([[$run->getKey(), $run->getKey()]], $heard);
        $this->assertNull($this->playing()->origin());
    }

    // Fails without: the depth of checking() counted, and not only noted
    public function test_a_check_called_in_a_run_by_hand_is_an_evaluations_until_the_outer_one_ends()
    {
        $read = function (): void {
            $this->seen[] = $this->playing()->origin();
            $this->evaluating[] = $this->playing()->evaluating();
        };
        $answered = null;
        $this->app->make(Registry::class)->node(new ClosureNode('checks', function () use ($read, &$answered) {
            $read();
            $answered = $this->playing()->checking(function () use ($read) {
                $this->playing()->checking($read);
                $read();

                return 'a miss';
            });
            $read();

            return new Outcome('out', ['text' => 'Checked.']);
        }));
        $this->flowOf('plain', 'checks');

        $run = $this->app->make(Plexus::class)->run('plain', ['text' => 'Hi']);

        $this->assertSame('done', $run->status, (string) $run->error);
        $this->assertSame('a miss', $answered);
        $this->assertSame([false, true, true, false], $this->evaluating);
        foreach ($this->seen as $origin) {
            $this->assertOriginIs($run, $origin);
        }
    }

    // Fails without: the depth of checking() lowered in a finally
    public function test_a_check_that_throws_leaves_nothing_being_checked()
    {
        try {
            $this->playing()->checking(fn () => throw new \RuntimeException('The check is broken.'));
            $this->fail('What the check threw did not come out.');
        } catch (\RuntimeException $error) {
            $this->assertSame('The check is broken.', $error->getMessage());
        }

        $this->assertFalse($this->playing()->evaluating());
    }

    // Fails without: during() and origin() reading only the model's attributes
    public function test_noting_a_run_and_reading_the_origin_make_no_statement()
    {
        $this->flowOf('plain', 'see');
        $run = $this->queued();
        $statements = 0;
        DB::listen(function () use (&$statements) {
            $statements++;
        });

        $origin = $this->playing()->during($run, fn () => $this->playing()->origin());

        $this->assertSame(0, $statements);
        $this->assertOriginIs($run, $origin);
    }

    /** @return array<string, array{bool}> */
    public static function plays(): array
    {
        return ['a play that ends' => [false], 'a play that throws' => [true]];
    }

    // Fails without: what is put off done in the finally of the outermost play, in the order given
    #[DataProvider('plays')]
    public function test_what_is_put_off_is_done_once_the_outermost_play_has_ended(bool $throws): void
    {
        $done = [];
        $adds = function (string $what) use (&$done) {
            $this->playing()->afterPlay(function () use ($what, &$done) {
                $done[] = [$what, $this->playing()->origin()?->run];
            });
        };

        try {
            $this->playing()->during(new Run, function () use ($adds, $throws, &$done) {
                $this->playing()->during(new Run, fn () => $adds('inner'));
                $adds('outer');
                $this->assertSame([], $done);

                return $throws ? throw new \LogicException('The play broke off.') : null;
            });
        } catch (\LogicException) {
        }
        $this->assertSame([['inner', null], ['outer', null]], $done);

        $adds('none played');
        $this->assertSame(['none played', null], $done[2] ?? null);
    }

    // Fails without: withEnding() holding back what a play inside it put off, and doing it however its own work ends
    #[DataProvider('plays')]
    public function test_what_is_put_off_waits_for_what_follows_the_play_too(bool $throws): void
    {
        $done = [];

        try {
            $this->playing()->withEnding(function () use ($throws, &$done) {
                $this->playing()->during(new Run, function () use (&$done) {
                    $this->playing()->afterPlay(function () use (&$done) {
                        $done[] = 'put off';
                    });
                });
                $done[] = 'told';

                return $throws ? throw new \LogicException('A listener failed.') : null;
            });
        } catch (\LogicException) {
        }

        $this->assertSame(['told', 'put off'], $done);
    }

    // Fails without: each piece taken off the list before it is done, by one loop alone, and its throw caught
    public function test_work_that_puts_off_more_or_throws_costs_no_other_work(): void
    {
        Exceptions::fake();
        $done = [];
        $broken = new \RuntimeException('The mail server is down.');

        $answer = $this->playing()->during(new Run, function () use (&$done, $broken) {
            $this->playing()->afterPlay(function () use (&$done) {
                $this->playing()->during(new Run, function () use (&$done) {
                    $this->playing()->afterPlay(function () use (&$done) {
                        $done[] = 'third';
                    });
                });
                $done[] = 'first';
            });
            $this->playing()->afterPlay(fn () => throw $broken);
            $this->playing()->afterPlay(function () use (&$done) {
                $done[] = 'second';
            });

            return 'answered';
        });

        $this->assertSame(['answered', ['first', 'second', 'third']], [$answer, $done]);
        $this->assertSame([$broken], Exceptions::reported());
    }
}
