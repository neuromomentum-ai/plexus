<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Exceptions\NoActiveVersion;
use NeuroMomentum\Plexus\Exceptions\NotOfThisFlow;
use NeuroMomentum\Plexus\Exceptions\UnknownFlow;
use NeuroMomentum\Plexus\Facades\Plexus as PlexusFacade;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;

class PlexusApiTest extends TestCase
{
    use RefreshDatabase;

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
}
