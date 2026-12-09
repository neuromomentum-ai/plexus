<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Evaluation\Overruling;
use NeuroMomentum\Plexus\Exceptions\OverruleRefused;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\WithoutOverruleHistoryMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A host that pulled the code of the overrules' history and has not run its migration: a sentence, not a 500. */
class WithoutOverruleHistoryMigrationTest extends TestCase
{
    use RefreshDatabase;
    use WithoutOverruleHistoryMigration;

    private const JUDGE = ['provider' => 'anthropic', 'model' => 'judge-1', 'instructions' => 'Flag a reply that says what the documents do not.', 'max_tokens' => 900];

    private const SENTENCE = 'The history of overrules is not there yet: run the migrations.';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
    }

    private function overruling(): Overruling
    {
        return $this->app->make(Overruling::class);
    }

    /** One quality case, one run, answered rightly and flagged by the judge alone: a failed evaluation, one play. */
    private function flagged(): Evaluation
    {
        $set = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        $this->app->make(Plexus::class)->cases('decide', ['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$set['cases'][2]]] + $set);
        $this->app->instance(Caller::class, new FakeCaller(
            new AgentResult('', ['kind' => 'answer', 'lang' => 'en', 'text' => 'We build agent flows for Laravel.'], [], 'stop', new Usage('anthropic', 'm1', 10, 5)),
            new AgentResult('', ['verdict' => 'flagged', 'quote' => 'for Laravel', 'why' => 'The documents never say that.'], [], 'stop', new Usage('anthropic', 'judge-1', 100, 20)),
        ));

        return $this->app->make(Evaluator::class)->play(Version::query()->latest('id')->firstOrFail(), 1);
    }

    /** The evaluation with its play overruled, through the rule that needs no new column. */
    private function overruled(): array
    {
        $evaluation = $this->flagged();
        $result = $evaluation->results()->sole();
        $this->overruling()->overrule($evaluation, $result, 'gedas', 'The documents do say it.');

        return [$evaluation->fresh(), $result->fresh()];
    }

    private function snapshot(Evaluation $evaluation, EvaluationResult $result): array
    {
        $result = $result->fresh();
        $evaluation = $evaluation->fresh();

        return [$result->overruled_at?->toIso8601String(), $result->overruled_by, $result->overrule_note, $evaluation->status, $evaluation->gate];
    }

    private function open(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('overrulePlexusJudge', fn (?Authenticatable $user) => true);
        $this->actingAs(new GenericUser(['id' => 7, 'email' => 'ada@example.com']));
    }

    public function test_a_withdrawal_is_refused_with_its_sentence_and_nothing_is_changed()
    {
        $this->withoutOverruleHistoryMigration(function () {
            [$evaluation, $result] = $this->overruled();
            $before = $this->snapshot($evaluation, $result);
            $this->assertNotNull($before[0], 'The play is overruled.');
            $this->assertSame('passed', $before[3]);

            $this->assertSame(self::SENTENCE, $this->overruling()->whyNotWithdrawn($evaluation, $result));
            try {
                $this->overruling()->withdraw($evaluation, $result, 'bo');
                $this->fail('The withdrawal was made.');
            } catch (OverruleRefused $refused) {
                $this->assertSame(self::SENTENCE, $refused->getMessage());
            }

            $this->assertSame($before, $this->snapshot($evaluation, $result));
        });
    }

    public function test_a_withdrawal_through_the_route_and_the_console_says_the_sentence()
    {
        $this->open();

        $this->withoutOverruleHistoryMigration(function () {
            [$evaluation, $result] = $this->overruled();
            $before = $this->snapshot($evaluation, $result);

            $this->call('DELETE', "/plexus/api/evaluations/{$evaluation->getKey()}/results/{$result->getKey()}/overrule", [], [], [], ['HTTP_ACCEPT' => 'application/json'])
                ->assertStatus(409)
                ->assertExactJson(['message' => self::SENTENCE]);

            $this->artisan('plexus:overrule', ['evaluation' => $evaluation->getKey(), 'case' => $result->case_id, 'run' => $result->run_index, '--by' => 'bo', '--withdraw' => true])
                ->expectsOutputToContain(self::SENTENCE)
                ->assertExitCode(1);

            $this->assertSame($before, $this->snapshot($evaluation, $result));
        });
    }

    public function test_the_schema_is_asked_last_so_a_refusal_by_another_rule_asks_nothing_of_it()
    {
        $this->withoutOverruleHistoryMigration(function () {
            $evaluation = $this->flagged();
            $result = $evaluation->results()->sole();
            $asked = [];
            DB::listen(function (QueryExecuted $query) use (&$asked) {
                if (preg_match('/information_schema|pragma_table/i', $query->sql)) {
                    $asked[] = $query->sql;
                }
            });

            $this->assertSame('That result is not overruled; there is nothing to withdraw.', $this->overruling()->whyNotWithdrawn($evaluation, $result));
            $this->assertSame([], $asked);

            // An overruled play of an evaluation that is still running, and of one played elsewhere: each its own
            // sentence.
            [$evaluation, $result] = $this->overruled();
            $asked = [];
            Evaluation::query()->whereKey($evaluation->getKey())->update(['status' => 'running']);
            $this->assertSame('The evaluation is still running; wait until it has finished.', $this->overruling()->whyNotWithdrawn($evaluation->fresh(), $result->fresh()));
            $this->assertSame([], $asked);

            Evaluation::query()->whereKey($evaluation->getKey())->update(['status' => 'passed', 'imported' => true]);
            $this->assertSame('This evaluation was played elsewhere: its overrules came with it and are not withdrawn here.', $this->overruling()->whyNotWithdrawn($evaluation->fresh(), $result->fresh()));
            $this->assertSame([], $asked);
        });
    }

    public function test_the_column_is_put_back_and_the_packages_tables_emptied_also_when_the_test_fails_inside()
    {
        $this->flagged();

        $this->withoutOverruleHistoryMigration(function () {
            $this->assertFalse(Schema::hasColumn('plexus_evaluation_results', 'overrule_history'));
        });
        $this->assertPutBack();

        $this->import();
        $this->flagged();
        try {
            $this->withoutOverruleHistoryMigration(fn () => throw new \RuntimeException('It failed inside.'));
        } catch (\RuntimeException) {
        }
        $this->assertPutBack();
    }

    private function import(): void
    {
        $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
    }

    private function assertPutBack(): void
    {
        $this->assertTrue(Schema::connection(config('plexus.connection'))->hasColumn('plexus_evaluation_results', 'overrule_history'));
        foreach (self::PLEXUS_TABLES as $table) {
            $this->assertSame(0, DB::connection(config('plexus.connection'))->table($table)->count(), $table);
        }
    }
}
