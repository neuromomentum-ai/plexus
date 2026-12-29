<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Exceptions\InputDoesNotFit;
use NeuroMomentum\Plexus\Exceptions\NoActiveVersion;
use NeuroMomentum\Plexus\Exceptions\NotOfThisFlow;
use NeuroMomentum\Plexus\Exceptions\UnknownFlow;
use NeuroMomentum\Plexus\Facades\Plexus as PlexusFacade;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Jobs\GoOnRun;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\CannotGoOn;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\Support\ApprovalFlow;
use NeuroMomentum\Plexus\Tests\Support\ClosureFlow;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\Support\WithoutForeignKeys;
use NeuroMomentum\Plexus\Tests\TestCase;

class PlexusApiTest extends TestCase
{
    use ApprovalFlow;
    use ClosureFlow;
    use RefreshDatabase;
    use TakesInput;
    use WithoutForeignKeys;

    private const ORDER = [['name' => 'order', 'type' => 'integer', 'required' => true]];

    private function file(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
    }

    private function answer(string $text): AgentResult
    {
        return new AgentResult('', ['kind' => 'answer', 'lang' => 'en', 'text' => $text], [], 'stop', new Usage('anthropic', 'm1', 1, 1));
    }

    private function fake(AgentResult ...$results): FakeCaller
    {
        $fake = new FakeCaller(...$results);
        $this->app->instance(Caller::class, $fake);

        return $fake;
    }

    public function test_the_facade_reaches_the_singleton()
    {
        $this->assertSame($this->app->make(Plexus::class), PlexusFacade::getFacadeRoot());
        $composer = json_decode(file_get_contents(__DIR__.'/../../composer.json'), true);
        $this->assertSame(PlexusFacade::class, $composer['extra']['laravel']['aliases']['Plexus']);
        // FlowAgent imports Illuminate\JsonSchema, so the package asks for it rather than relying on laravel/ai's.
        $this->assertArrayHasKey('illuminate/json-schema', $composer['require']);
    }

    public function test_the_host_says_why_it_cannot_evaluate_and_the_registry_keeps_the_answer_only_when_it_is_a_sentence_blanks_around_it_kept()
    {
        $registry = $this->app->make(Registry::class);
        $this->assertNull($registry->whyUnableToEvaluate());

        foreach ([['No worker is running.', 'No worker is running.'], [' No worker is running.'.PHP_EOL, ' No worker is running.'.PHP_EOL], [null, null], ['', null], ['   ', null], ["\n", null], ["\t\r\n ", null], [3, null], [['x'], null], [false, null]] as [$answer, $expected]) {
            PlexusFacade::unableToEvaluate(fn () => $answer);
            $this->assertSame($expected, $registry->whyUnableToEvaluate(), var_export($answer, true));
        }

        PlexusFacade::unableToEvaluate(fn () => throw new \LogicException('asked'));
        $this->expectException(\LogicException::class);
        $registry->whyUnableToEvaluate();
    }

    public function test_an_unknown_flow_names_its_slug()
    {
        $this->expectException(UnknownFlow::class);
        $this->expectExceptionMessage('ghost');
        $this->app->make(Plexus::class)->flow('ghost');
    }

    public function test_a_flow_is_found_by_its_slug_whatever_the_database_ignores()
    {
        // MySQL's and MariaDB's collations ignore case and trailing blanks; a slug is lower case, and found as stored.
        $plexus = $this->app->make(Plexus::class);
        $plexus->import($this->file());

        $this->assertSame('decide', $plexus->flow('decide')->slug);
        foreach (['DECIDE', 'Decide', 'decide ', 'décide'] as $slug) {
            try {
                $plexus->flow($slug);
                $this->fail("The flow was found by {$slug}.");
            } catch (UnknownFlow) {
                $this->addToAssertionCount(1);
            }
        }
        config(['plexus.digest.to' => 'owner@example.com']);
        $this->artisan('plexus:digest', ['flow' => 'DECIDE'])->expectsOutput('There is no flow called DECIDE.')->assertExitCode(1);
    }

    public function test_a_thread_key_that_differs_only_by_case_is_compared_as_the_database_compares_it()
    {
        // Whether user and User are one key is the database's word: one under MariaDB's collation, two on
        // SQLite. On neither does the second key raise against the unique index.
        $plexus = $this->app->make(Plexus::class);
        $plexus->import($this->file());
        $first = $plexus->thread('decide', 'user');
        $second = $plexus->thread('decide', 'User');

        $one = DB::table('plexus_threads')->where('thread_key', 'user')->where('thread_key', 'User')->exists();
        $this->assertSame($one, $first->is($second));
        $this->assertSame($one ? 1 : 2, DB::table('plexus_threads')->count());
    }

    public function test_flow_ids_are_compared_as_numbers_whatever_type_the_driver_returns()
    {
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import($this->file());
        $thread = $plexus->thread('decide', 'user');
        $this->fake($this->answer('Hello.'));
        // Some drivers return a foreign key as a string.
        $version->setRawAttributes(['flow_id' => (string) $version->flow_id] + $version->getAttributes(), true);
        $thread->setRawAttributes(['flow_id' => (string) $thread->flow_id] + $thread->getAttributes(), true);

        $this->assertSame('done', $plexus->run('decide', ['text' => 'hi'], $thread, $version)->status);
    }

    public function test_running_without_an_active_version_throws()
    {
        $plexus = $this->app->make(Plexus::class);
        $plexus->import($this->file());

        $this->expectException(NoActiveVersion::class);
        $plexus->run('decide', ['text' => 'hi']);
    }

    public function test_a_given_draft_runs_though_it_is_not_active()
    {
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import($this->file());
        $this->fake($this->answer('Hello.'));

        $run = $plexus->run('decide', ['text' => 'hi'], version: $version);

        $this->assertSame('done', $run->status);
        $this->assertSame('Hello.', $run->output['text']);
        $this->assertSame('manual', $run->triggered_by);
    }

    // Fails without: Version::draft() and a run left without Pieces, so a key the node does not give renders as nothing.
    public function test_a_version_drafted_in_code_that_reads_a_key_its_node_does_not_give_is_drafted_and_runs()
    {
        $registry = $this->app->make(Registry::class);
        $flow = Flow::create(['slug' => 'sorted', 'name' => 'Sorted']);
        $version = Version::draft($flow, Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'sort', 'type' => 'agent', 'config' => ['instructions' => 'Sort it.']],
            ['id' => 'end', 'type' => 'output', 'config' => ['text' => '[{{ nodes.sort.txt }}]']],
        ], 'edges' => [
            ['from' => 'start', 'port' => 'out', 'to' => 'sort'],
            ['from' => 'sort', 'port' => 'out', 'to' => 'end'],
        ]], $registry), []);
        $version->markPassed(['hash' => $version->hash, 'passed' => true]);
        $version->activate();
        $this->fake(new AgentResult('Sorted.', null, [], 'stop', new Usage('anthropic', 'm1', 1, 1)));

        $run = $this->app->make(Plexus::class)->run('sorted', ['text' => 'hi']);

        $this->assertSame(RunStatus::DONE, $run->status);
        $this->assertSame('[]', $run->output['text']);
    }

    public function test_the_active_version_runs_and_a_thread_makes_it_a_chat()
    {
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import($this->file());
        $version->markPassed(['hash' => $version->hash, 'passed' => true]);
        $version->activate();
        $fake = $this->fake($this->answer('One.'), $this->answer('Two.'));

        $thread = $plexus->thread('decide', 'user-1');
        $first = $plexus->run('decide', ['text' => 'a'], $thread);
        $second = $plexus->run('decide', ['text' => 'b'], $plexus->thread('decide', 'user-1'));

        $this->assertSame('chat', $first->triggered_by);
        $this->assertSame('user-1', $thread->thread_key);
        $this->assertSame($first->thread_id, $second->thread_id);
        $this->assertSame([], $fake->specs[0]->messages);
        $this->assertSame([
            ['role' => 'user', 'text' => 'a'],
            ['role' => 'assistant', 'text' => 'One.'],
        ], $fake->specs[1]->messages);
    }

    public function test_a_thread_without_a_key_is_new_every_time()
    {
        $plexus = $this->app->make(Plexus::class);
        $plexus->import($this->file());

        $this->assertFalse($plexus->thread('decide')->is($plexus->thread('decide')));
    }

    public function test_a_failed_run_comes_back_as_a_run()
    {
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import($this->file());
        $this->fake(new AgentResult('', null, [], 'error', new Usage('anthropic', 'm1', 1, 1)));

        $run = $plexus->run('decide', ['text' => 'hi'], version: $version);

        $this->assertSame('failed', $run->status);
        $this->assertNotNull($run->error);
    }

    public function test_a_version_or_thread_of_another_flow_is_refused()
    {
        $plexus = $this->app->make(Plexus::class);
        $a = $plexus->import($this->file());
        $other = $this->file();
        $other['flow'] = ['slug' => 'other', 'name' => 'Other'];
        $b = $plexus->import($other);
        $this->fake($this->answer('x'));

        try {
            $plexus->run('decide', ['text' => 'hi'], version: $b);
            $this->fail('A version of another flow should be refused.');
        } catch (NotOfThisFlow $error) {
            $this->assertStringContainsString('decide', $error->getMessage());
            $this->assertStringContainsString('other', $error->getMessage());
        }

        $this->expectException(NotOfThisFlow::class);
        $plexus->run('decide', ['text' => 'hi'], $plexus->thread('other'), $a);
    }

    // Fails without: Plexus::run() checking the input against the list of the version it plays
    public function test_run_throws_for_an_input_that_does_not_fit_and_stores_no_run()
    {
        $version = $this->withInput($this->flowThat('orders'), self::ORDER);

        try {
            $this->plexus()->run('orders', []);
            $this->fail('An input that does not fit should be thrown.');
        } catch (InputDoesNotFit $error) {
            $this->assertSame(['order' => ['order is required']], $error->problems());
            $this->assertSame($version->number, $error->version);
        }
        $this->assertSame(0, Run::count());
    }

    // Fails without: the input handed to the run as it was given, with a key the list does not name
    public function test_an_input_that_fits_runs_with_what_it_was_given()
    {
        $this->withInput($this->flowThat('orders'), self::ORDER);

        $run = $this->plexus()->run('orders', ['order' => 7, 'more' => 'x']);

        $this->assertSame('done', $run->status);
        $this->assertSameStored(['order' => 7, 'more' => 'x'], Run::sole()->input);
    }

    // Fails without: the check asked of the version that run() plays, the one given or else the active one
    public function test_the_version_played_is_the_one_checked()
    {
        $flow = $this->flowThat('orders');
        $plain = $flow->activeVersion;
        $listed = $this->withInput($flow, self::ORDER);

        $this->assertSame('done', $this->plexus()->run('orders', [], version: $plain)->status);

        $flow->update(['active_version_id' => $plain->getKey()]);
        $this->assertSame('done', $this->plexus()->run('orders', [])->status);
        $this->expectException(InputDoesNotFit::class);
        $this->plexus()->run('orders', [], version: $listed);
    }

    // Fails without: the check asked after the refusal while an evaluation plays a run, in run() and in queue()
    public function test_while_an_evaluation_plays_run_and_queue_answer_the_refusal_whatever_the_input()
    {
        Queue::fake();
        $this->withInput($this->flowThat('second'), self::ORDER);
        $ran = $queued = null;
        $first = $this->flowThat('first', function () use (&$ran, &$queued) {
            $ran = $this->plexus()->run('second', []);
            $queued = $this->plexus()->queue('second', []);
        });

        $this->app->make(Interpreter::class)->run($first->activeVersion, ['text' => 'Hi'], null, StartedBy::EVALUATION);

        foreach ([$ran, $queued] as $answered) {
            $this->assertInstanceOf(Run::class, $answered);
            $this->assertSame([RunStatus::REFUSED, RunFailure::EVALUATING, false], [$answered->status, $answered->failure, $answered->exists]);
        }
        Queue::assertNothingPushed();
    }

    // Fails without: InputFields::of() answering null for a stored list it cannot read, so that nothing is checked
    public function test_a_stored_version_whose_list_cannot_be_read_runs_unchecked()
    {
        $flow = $this->flowThat('orders');
        $this->storeTriggerConfig($flow->activeVersion, ['input' => 'x']);

        $this->assertSame('done', $this->plexus()->run('orders', [])->status);
    }

    // Fails without: the check asked where a start is asked for, and never by the interpreter as it begins or resumes
    public function test_a_run_the_interpreter_begins_is_not_checked_as_it_waits_or_goes_on()
    {
        $this->fake($this->drafted('Draft one.'));
        $this->news();
        $version = $this->withInput($this->flow, self::ORDER);
        $interpreter = $this->app->make(Interpreter::class);

        $run = $interpreter->run($version, ['more' => 'x']);

        $this->assertSame('waiting', $run->status);
        $wait = $this->waitOf($run);
        $this->answeredByHand($wait, 'yes');
        $this->assertTrue($interpreter->resume($this->claimedByHand($wait), $wait));
        $this->assertSame(['done', ['more' => 'x']], [$run->fresh()->status, $run->fresh()->input]);
    }

    /** A stored run of the flow `sends`, asked for as by `ann`, whose one step failed. */
    private function aFailedRun(): Run
    {
        config(['plexus.queue.connection' => 'database']);
        if (Flow::query()->where('slug', 'sends')->doesntExist()) {
            $this->flowThat('sends', fn () => throw new \RuntimeException('no'));
        }

        return $this->plexus()->run('sends', ['text' => 'Hi'], caller: 'ann', tag: 'news');
    }

    // Fails without: goOn()
    public function test_an_application_sends_a_failed_run_on()
    {
        $first = $this->aFailedRun();
        $second = $this->aFailedRun();
        Queue::fake();

        $sent = [$this->plexus()->goOn($first, ' ada '), $this->plexus()->goOn($second->getKey(), 'ada')];

        $this->assertSame([RunStatus::QUEUED, RunStatus::QUEUED], array_column($sent, 'status'));
        Queue::assertPushed(GoOnRun::class, 2);
        $this->assertSame(['ada', 'ada'], Halt::query()->orderBy('id')->pluck('by')->all());
    }

    // Fails without: the reason let out as the exception, and a run found before anything is asked of it
    public function test_a_run_that_cannot_go_on_is_an_exception_with_its_reason()
    {
        $run = $this->aFailedRun();
        Run::query()->whereKey($run->getKey())->update(['status' => RunStatus::DONE]);

        try {
            $this->plexus()->goOn($run, 'ada');
            $this->fail('The run went on.');
        } catch (CannotGoOn $error) {
            $this->assertSame(CannotGoOn::NOT_FAILED, $error->reason);
        }

        $this->expectException(ModelNotFoundException::class);
        $this->plexus()->goOn(999_999, 'ada');
    }

    // Fails without: the fence's refusal given back as a run that holds the stored one's columns
    public function test_a_refused_going_on_is_a_run_that_is_not_stored()
    {
        $run = $this->aFailedRun();
        Flow::query()->whereKey($run->flow_id)->sole()->update(['settings' => ['budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0]]]);
        DB::table('plexus_steps')->where('run_id', $run->getKey())->update(['cost_usd' => 2.0]);
        Queue::fake();

        $answer = $this->plexus()->goOn($run, 'ada');

        $this->assertSame(
            [false, RunStatus::REFUSED, 'budget', $run->flow_id, $run->version_id, 'manual', 'ann', 'news', ['text' => 'Hi']],
            [$answer->exists, $answer->status, $answer->failure, $answer->flow_id, $answer->version_id, $answer->triggered_by, $answer->caller, $answer->tag, $answer->input],
        );
        $this->assertArrayHasKey('text', $answer->output);
        $this->assertSame([RunStatus::FAILED, 1], [$run->fresh()->status, Run::query()->count()]);
        Queue::assertNothingPushed();
    }

    // Fails without: the name asked for before the run goes on
    public function test_a_going_on_needs_a_name()
    {
        $run = $this->aFailedRun();
        Queue::fake();

        try {
            $this->plexus()->goOn($run, '  ');
            $this->fail('The run went on for nobody.');
        } catch (\InvalidArgumentException $error) {
            $this->assertSame(Wait::NAMELESS, $error->getMessage());
        }

        Queue::assertNothingPushed();
    }

    // Fails without: a going on refused while an evaluation plays, as run() and queue() are
    public function test_while_an_evaluation_plays_a_going_on_is_refused_and_nothing_is_written()
    {
        $run = $this->aFailedRun();
        Queue::fake();
        $answer = $nameless = null;
        $first = $this->flowThat('first', function () use ($run, &$answer, &$nameless) {
            try {
                $this->plexus()->goOn($run, ' ');
            } catch (\InvalidArgumentException $error) {
                $nameless = $error->getMessage();
            }
            $answer = $this->plexus()->goOn($run, 'ada');
        });
        $before = DB::table('plexus_runs')->find($run->getKey());

        $this->app->make(Interpreter::class)->run($first->activeVersion, ['text' => 'Hi'], null, StartedBy::EVALUATION);

        $this->assertSame(Wait::NAMELESS, $nameless);
        $this->assertSame([false, RunStatus::REFUSED, RunFailure::EVALUATING], [$answer->exists, $answer->status, $answer->failure]);
        $this->assertEquals($before, DB::table('plexus_runs')->find($run->getKey()));
        Queue::assertNothingPushed();
    }

    // Fails without: the flow and version asked for before the refused run is made of them
    public function test_while_an_evaluation_plays_a_run_whose_version_is_gone_is_told_so()
    {
        $run = $this->aFailedRun();
        // A version deleted by hand, which the foreign keys of the package would not leave a run of.
        $this->withoutForeignKeys(fn () => $run->update(['version_id' => 999_999]));
        $reason = null;
        $first = $this->flowThat('first', function () use ($run, &$reason) {
            try {
                $this->plexus()->goOn($run, 'ada');
            } catch (CannotGoOn $error) {
                $reason = $error->reason;
            }
        });

        $this->app->make(Interpreter::class)->run($first->activeVersion, ['text' => 'Hi'], null, StartedBy::EVALUATION);

        $this->assertSame(CannotGoOn::GONE, $reason);
    }
}
