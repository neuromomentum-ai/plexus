<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Dashboard\Resources\EvaluationResource;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Evaluation\Overruling;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;

/** Overruling the judge from the browser: what it would change, the overrule, and its withdrawal. */
class OverrulingEndpointTest extends TestCase
{
    use RefreshDatabase;

    private const JUDGE = ['provider' => 'anthropic', 'model' => 'judge-1', 'instructions' => 'Flag a reply that says what the documents do not.', 'max_tokens' => 900];

    private const NO_NAME = 'Your name could not be read, so the overrule cannot be recorded.';

    private const NO_NAME_TO_WITHDRAW = 'Your name could not be read, so the withdrawal cannot be recorded.';

    private Version $version;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-01 10:00:00');
        $this->version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true));
    }

    /** One who may look and overrule, signed in as ada@example.com. */
    private function open(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('overrulePlexusJudge', fn (?Authenticatable $user) => true);
        $this->actingAs(new GenericUser(['id' => 7, 'email' => 'ada@example.com']));
    }

    /** One who may look and overrule, as a guest the gates let in: no name can be read. */
    private function openToAGuest(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('overrulePlexusJudge', fn (?Authenticatable $user) => true);
    }

    private function cases(array $change = []): array
    {
        return $change + json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true);
    }

    private function decide(string $kind, string $text = ''): AgentResult
    {
        return new AgentResult('', ['kind' => $kind, 'lang' => 'en', 'text' => $text], [], 'stop', new Usage('anthropic', 'm1', 10, 5));
    }

    private function judged(string $verdict): AgentResult
    {
        return new AgentResult('', ['verdict' => $verdict, 'quote' => 'for Laravel', 'why' => 'The documents never say that.'], [], 'stop', new Usage('anthropic', 'judge-1', 100, 20));
    }

    /** One quality case at one run, answered rightly and flagged by the judge alone: a failed evaluation, one play. */
    private function flagged(int $played = 1): Evaluation
    {
        $this->app->make(Plexus::class)->cases('decide', $this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->cases()['cases'][2]]]));
        $this->app->instance(Caller::class, new FakeCaller($this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged')));

        return $this->app->make(Evaluator::class)->play($this->version->fresh(), $played);
    }

    private function play(Evaluation $evaluation): EvaluationResult
    {
        return $evaluation->results()->sole();
    }

    private function overruled(Evaluation $evaluation): EvaluationResult
    {
        $this->app->make(Overruling::class)->overrule($evaluation, $this->play($evaluation), 'gedas', 'The documents do say it.');

        return $this->play($evaluation);
    }

    private function address(Evaluation|string $evaluation, EvaluationResult|string $result): string
    {
        $id = $evaluation instanceof Evaluation ? $evaluation->getKey() : $evaluation;
        $play = $result instanceof EvaluationResult ? $result->getKey() : $result;

        return "/plexus/api/evaluations/{$id}/results/{$play}/overrule";
    }

    private function foresee(Evaluation|string $evaluation, EvaluationResult|string $result)
    {
        return $this->getJson($this->address($evaluation, $result));
    }

    /** @return array<string, list<array<string, mixed>>> every row of every plexus_ table */
    private function rows(): array
    {
        return collect(['plexus_flows', 'plexus_versions', 'plexus_evaluations', 'plexus_evaluation_results'])->mapWithKeys(fn (string $table) => [
            $table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ])->all();
    }

    /** The foresight, asserted to have written nothing. */
    private function foreseenWritingNothing(Evaluation $evaluation, EvaluationResult $result): array
    {
        $before = $this->rows();
        $writing = [];
        DB::listen(function (QueryExecuted $query) use (&$writing) {
            if (! preg_match('/^\s*select\b/i', $query->sql)) {
                $writing[] = $query->sql;
            }
        });

        $body = $this->foresee($evaluation, $result)->assertOk()->json();

        $this->assertSame([], $writing, 'The foresight ran a statement that is not a select: '.($writing[0] ?? ''));
        $this->assertSame($before, $this->rows());

        return $body;
    }

    /** A foresight that is refused: the sentence, and nothing of what would change. */
    private function assertRefused(array $body, string $does, string $refusal, ?string $by = 'ada@example.com'): void
    {
        $this->assertSame(['does' => $does, 'refusal' => $refusal, 'by' => $by, 'gate' => null, 'evaluation' => null, 'version' => null], $body);
    }

    public function test_the_foresight_of_a_withdrawal_on_an_evaluation_closed_before_its_gate_was_drawn_says_no_gate(): void
    {
        $this->open();
        $evaluation = $this->flagged();
        $overruled = $this->overruled($evaluation);
        // Reopened by a replay and stopped before its gate was drawn, the overrule still standing.
        $evaluation->update(['status' => 'error', 'gate' => null]);

        $body = $this->foreseenWritingNothing($evaluation->fresh(), $overruled);

        $this->assertSame('withdraw', $body['does']);
        $this->assertNull($body['refusal']);
        $this->assertNull($body['gate'], 'Group lines drawn now would be of half an evaluation.');
        $this->assertSame('The evaluation ended in an error and stays one.', $body['evaluation']);
        $this->assertNull($body['version']);
    }

    public function test_the_foresight_of_an_overrule_says_the_gates_shaped_as_the_evaluations_and_what_would_become_of_it_and_its_version(): void
    {
        $this->open();
        $evaluation = $this->flagged();
        $result = $this->play($evaluation);
        $shaped = new EvaluationResource;

        $body = $this->foreseenWritingNothing($evaluation, $result);

        $this->assertSame(['does', 'refusal', 'by', 'gate', 'evaluation', 'version'], array_keys($body));
        $this->assertSame('overrule', $body['does']);
        $this->assertNull($body['refusal']);
        $this->assertSame('ada@example.com', $body['by']);
        $this->assertSame('The evaluation would pass.', $body['evaluation']);
        $this->assertSame('Version 1 would be marked passed.', $body['version']);
        $this->assertSame(['before', 'after'], array_keys($body['gate']));
        // The gate before is the one stored, shaped as the evaluation's own answer shapes it.
        $this->assertEquals($this->getJson('/plexus/api/evaluations/'.$evaluation->getKey())->json('evaluation.gate'), $body['gate']['before']);
        $this->assertFalse($body['gate']['before']['passed']);
        $this->assertTrue($body['gate']['after']['passed']);

        // What it said is what the overrule does.
        $this->app->make(Overruling::class)->overrule($evaluation, $result, 'ada@example.com', 'Fine.');
        $this->assertEquals($shaped->gate($evaluation->fresh()->gate), $body['gate']['after']);
        $this->assertSame('passed', $evaluation->fresh()->status);
        $this->assertSame('passed', $this->version->fresh()->state);
    }

    public function test_the_foresight_of_a_withdrawal_says_the_version_would_be_a_draft_again(): void
    {
        $this->open();
        $evaluation = $this->flagged();
        $result = $this->overruled($evaluation);

        $body = $this->foreseenWritingNothing($evaluation, $result);

        $this->assertSame('withdraw', $body['does']);
        $this->assertNull($body['refusal']);
        $this->assertSame('ada@example.com', $body['by']);
        $this->assertTrue($body['gate']['before']['passed']);
        $this->assertFalse($body['gate']['after']['passed']);
        $this->assertSame('The evaluation would no longer pass.', $body['evaluation']);
        $this->assertSame('Version 1 would lose its pass and be a draft again.', $body['version']);
    }

    public function test_the_foresight_of_a_withdrawal_under_the_active_version_says_it_stays_active(): void
    {
        $this->open();
        $evaluation = $this->flagged();
        $result = $this->overruled($evaluation);
        $this->version->fresh()->activate();

        $body = $this->foreseenWritingNothing($evaluation, $result);

        $this->assertSame('Version 1 is the active one: it would stay active, and once retired it would need a new pass.', $body['version']);
    }

    public function test_the_foresight_of_an_overrule_whose_version_follows_a_later_evaluation_says_so(): void
    {
        $this->open();
        $first = $this->flagged();
        $this->travelTo('2026-12-01 11:00:00');
        $second = $this->flagged();

        $body = $this->foreseenWritingNothing($first, $this->play($first));

        $this->assertSame('The evaluation would pass.', $body['evaluation']);
        $this->assertSame("Version 1's mark follows evaluation {$second->getKey()}, so it would not change.", $body['version']);
    }

    public function test_the_foresight_of_an_overrule_of_an_evaluation_that_does_not_count_says_so(): void
    {
        $this->open();
        $evaluation = $this->flagged();
        // The set now asks for three runs: one played says nothing of the version as released.
        $this->app->make(Plexus::class)->cases('decide', $this->cases(['runs' => 3, 'judge' => self::JUDGE, 'cases' => [$this->cases()['cases'][2]]]));
        Evaluation::whereKey($evaluation->getKey())->update(['cases_hash' => $this->version->flow->fresh()->cases_hash]);

        $body = $this->foreseenWritingNothing($evaluation->fresh(), $this->play($evaluation));

        $this->assertSame('The evaluation would pass.', $body['evaluation']);
        $this->assertSame("This evaluation does not count for version 1 now, so the version's mark would not change.", $body['version']);
    }

    /** @return array<string, array{0: \Closure(Evaluation, EvaluationResult): void, 1: string}> each refusal of an overrule, made of a flagged play */
    private function overruleRefusals(): array
    {
        return [
            'running' => [fn (Evaluation $e, EvaluationResult $r) => $e->update(['status' => 'running']), 'The evaluation is still running; wait until it has finished.'],
            'error' => [fn (Evaluation $e, EvaluationResult $r) => $r->update(['result' => 'error']), 'That result is an error, and an error is never overruled.'],
            'pass' => [fn (Evaluation $e, EvaluationResult $r) => $r->update(['result' => 'pass']), 'That result passed; there is nothing to overrule.'],
            'checks' => [fn (Evaluation $e, EvaluationResult $r) => $r->update(['checks_passed' => false]), 'That result failed the case\'s own checks, and only a miss by the judge\'s flag alone may be overruled.'],
            'imported' => [fn (Evaluation $e, EvaluationResult $r) => $e->update(['imported' => true]), 'This evaluation was played elsewhere: it is not overruled here.'],
            'no gate' => [fn (Evaluation $e, EvaluationResult $r) => $e->update(['status' => 'error', 'gate' => null]), 'The evaluation was closed before its gate was drawn; replay what is missing first.'],
            'replaced' => [fn (Evaluation $e, EvaluationResult $r) => $e->update(['cases_hash' => str_repeat('0', 64)]), 'This evaluation played a case set that has since been replaced.'],
        ];
    }

    public function test_the_foresight_of_each_refused_overrule_says_why_and_nothing_else_and_writes_nothing(): void
    {
        $this->open();

        foreach ($this->overruleRefusals() as $name => [$make, $sentence]) {
            $evaluation = $this->flagged();
            $result = $this->play($evaluation);
            $make($evaluation, $result);

            $this->assertRefused($this->foreseenWritingNothing($evaluation->fresh(), $result->fresh()), 'overrule', $sentence);
        }
    }

    public function test_the_foresight_of_each_refused_withdrawal_says_why_and_writes_nothing(): void
    {
        $this->open();
        $refusals = [
            'running' => [fn (Evaluation $e) => $e->update(['status' => 'running']), 'The evaluation is still running; wait until it has finished.'],
            'imported' => [fn (Evaluation $e) => $e->update(['imported' => true]), 'This evaluation was played elsewhere: its overrules came with it and are not withdrawn here.'],
            'replaced' => [fn (Evaluation $e) => $e->update(['cases_hash' => str_repeat('0', 64)]), 'This evaluation played a case set that has since been replaced.'],
        ];

        foreach ($refusals as $name => [$make, $sentence]) {
            $evaluation = $this->flagged();
            $result = $this->overruled($evaluation);
            $make($evaluation);

            $this->assertRefused($this->foreseenWritingNothing($evaluation->fresh(), $result), 'withdraw', $sentence);
        }
    }

    // Fails without: Overruling::caseSet() asks caseSetOrProblems(), so a throwing check is the refusal of cases that no longer validate
    public function test_a_check_that_now_throws_refuses_the_foresight_the_overrule_and_the_withdrawal_as_cases_that_no_longer_validate(): void
    {
        $this->open();
        $unreadable = "The flow decide's stored cases no longer validate here:";
        $evaluation = $this->flagged();
        $result = $this->play($evaluation);
        $overruled = $this->flagged();
        $standing = $this->overruled($overruled);
        $before = $this->rows();

        $answers = [];
        foreach (['no longer validates' => fn () => 'never', 'throws' => fn () => throw new \RuntimeException('The host broke.')] as $name => $check) {
            $this->app->make(Registry::class)->check('ends_at', $check, ['node']);
            Exceptions::fake();
            $answers[$name] = [
                $this->foresee($evaluation, $result)->assertOk()->json(),
                $this->overrule($evaluation, $result)->assertStatus(409)->json(),
                $this->withdraw($overruled, $standing)->assertStatus(409)->json(),
            ];
        }

        $this->assertSame($answers['no longer validates'], $answers['throws']);
        $this->assertSame($unreadable, $answers['throws'][1]['message']);
        $this->assertStringNotContainsString('The host broke.', json_encode($answers['throws']));
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
        $this->assertSame($before, $this->rows());
    }

    public function test_with_no_name_to_record_the_foresight_says_so_in_each_direction_after_the_rules(): void
    {
        $this->openToAGuest();
        $evaluation = $this->flagged();
        $result = $this->play($evaluation);

        $this->assertRefused($this->foreseenWritingNothing($evaluation, $result), 'overrule', self::NO_NAME, null);

        $overruled = $this->overruled($evaluation);
        $this->assertRefused($this->foreseenWritingNothing($evaluation->fresh(), $overruled), 'withdraw', self::NO_NAME_TO_WITHDRAW, null);

        // A rule's refusal comes first.
        $evaluation->update(['imported' => true]);
        $this->assertRefused($this->foreseenWritingNothing($evaluation->fresh(), $overruled), 'withdraw', 'This evaluation was played elsewhere: its overrules came with it and are not withdrawn here.', null);
    }

    public function test_the_foresight_needs_the_ability_to_overrule_and_no_other_stands_in_for_it(): void
    {
        $evaluation = $this->flagged();
        $result = $this->play($evaluation);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => true);
        Gate::define('activatePlexus', fn (?Authenticatable $user) => true);

        $this->foresee($evaluation, $result)->assertForbidden();
        // Asked before anything is looked for.
        $this->foresee('999', 'abc')->assertForbidden();
        Gate::define('overrulePlexusJudge', fn (?Authenticatable $user) => false);
        $this->foresee($evaluation, $result)->assertForbidden();

        Gate::define('overrulePlexusJudge', fn (?Authenticatable $user) => true);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);
        $this->foresee($evaluation, $result)->assertForbidden();

        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $this->foresee($evaluation, $result)->assertOk();
    }

    public function test_the_foresight_of_nothing_or_of_a_result_of_another_evaluation_is_not_found(): void
    {
        $this->open();
        $one = $this->flagged();
        $two = $this->flagged();
        $result = $this->play($one);

        foreach ([
            [$two, $result],
            [$one, '99999'],
            [$one, 'abc'],
            [$one, '99999999999999999999999'],
            ['99999', $result],
            ['abc', $result],
            ['1.5', $result],
        ] as [$evaluation, $play]) {
            $this->foresee($evaluation, $play)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
    }

    /** @param  array<string, mixed>|string  $body */
    private function overrule(Evaluation|string $evaluation, EvaluationResult|string $result, array|string $body = ['note' => 'The documents do say it.'], string $type = 'application/json')
    {
        return $this->call('POST', $this->address($evaluation, $result), [], [], [], ['CONTENT_TYPE' => $type, 'HTTP_ACCEPT' => 'application/json'], is_array($body) ? json_encode((object) $body) : $body);
    }

    /** What the play's own address answers for it now. */
    private function resultRead(Evaluation $evaluation, EvaluationResult $result): array
    {
        return $this->getJson("/plexus/api/evaluations/{$evaluation->getKey()}/results/{$result->getKey()}")->assertOk()->json('result');
    }

    public function test_an_overrule_stores_who_when_and_why_draws_the_gate_and_answers_the_play_as_its_address_does(): void
    {
        $this->open();
        $evaluation = $this->flagged();
        $result = $this->play($evaluation);
        $foreseen = $this->foresee($evaluation, $result)->json();

        $body = $this->overrule($evaluation, $result, ['note' => "  The documents do say it.\n<b>See the FAQ.</b>  "])->assertOk()->json();

        $stored = $result->fresh();
        $this->assertSame('ada@example.com', $stored->overruled_by);
        $this->assertSame('2026-12-01T10:00:00+00:00', $stored->overruled_at->toIso8601String());
        $this->assertSame("The documents do say it.\n<b>See the FAQ.</b>", $stored->overrule_note, 'Trimmed, and kept as written.');

        $this->assertSame(['result', 'evaluation', 'changed', 'notes'], array_keys($body));
        $this->assertSame($this->resultRead($evaluation, $result), $body['result']);
        $this->assertSame(['by' => 'ada@example.com', 'at' => '2026-12-01T10:00:00+00:00', 'note' => "The documents do say it.\n<b>See the FAQ.</b>"], $body['result']['overruled']);
        $this->assertSame(['id' => $evaluation->getKey(), 'status' => 'passed', 'overruled' => 1], $body['evaluation']);
        $this->assertTrue($body['changed']);
        // What it came to, in the console's own sentence: said only because the version's mark names this evaluation now.
        $this->assertSame(['The evaluation now passes, and its version is marked passed.'], $body['notes']);
        $this->assertSame($evaluation->getKey(), $this->version->fresh()->passedById());

        // What the foresight said is what was done.
        $this->assertEquals($foreseen['gate']['after'], $this->getJson('/plexus/api/evaluations/'.$evaluation->getKey())->json('evaluation.gate'));
        $this->assertSame('passed', $evaluation->fresh()->status);
        $this->assertSame('passed', $this->version->fresh()->state);
    }

    public function test_an_overrule_of_an_evaluation_a_later_one_follows_says_why_the_version_is_not_marked(): void
    {
        $this->open();
        $first = $this->flagged();
        $this->travelTo('2026-12-01 11:00:00');
        $second = $this->flagged();

        $body = $this->overrule($first, $this->play($first))->assertOk()->json();

        $this->assertSame(['id' => $first->getKey(), 'status' => 'passed', 'overruled' => 1], $body['evaluation']);
        $this->assertTrue($body['changed']);
        $this->assertSame(["The evaluation now passes. The version is not marked passed: a later evaluation of it failed (#{$second->getKey()})."], $body['notes']);
        $this->assertSame('draft', $this->version->fresh()->state);
        $this->assertNull($this->version->fresh()->passedById());
    }

    public function test_an_overrule_of_an_evaluation_whose_versions_mark_follows_a_later_pass_says_so_and_not_that_it_is_marked(): void
    {
        $this->open();
        $first = $this->flagged();
        $this->travelTo('2026-12-01 11:00:00');
        $this->app->instance(Caller::class, new FakeCaller($this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('clean')));
        $second = $this->app->make(Evaluator::class)->play($this->version->fresh());
        $this->assertSame($second->getKey(), $this->version->fresh()->passedById());

        $body = $this->overrule($first, $this->play($first))->assertOk()->json();

        $this->assertTrue($body['changed']);
        $this->assertSame(["The evaluation now passes. The version is not marked passed: a later evaluation of it stands (#{$second->getKey()})."], $body['notes']);
        $this->assertSame($second->getKey(), $this->version->fresh()->passedById(), 'The mark follows the later pass, not this one.');
    }

    public function test_an_overrule_of_an_evaluation_that_does_not_count_now_says_why_the_version_is_not_marked(): void
    {
        $this->open();
        $evaluation = $this->flagged();
        // The set now asks for three runs: one played says nothing of the version as released.
        $this->app->make(Plexus::class)->cases('decide', $this->cases(['runs' => 3, 'judge' => self::JUDGE, 'cases' => [$this->cases()['cases'][2]]]));
        Evaluation::whereKey($evaluation->getKey())->update(['cases_hash' => $this->version->flow->fresh()->cases_hash]);

        $body = $this->overrule($evaluation->fresh(), $this->play($evaluation))->assertOk()->json();

        $this->assertTrue($body['changed']);
        $this->assertSame(['The evaluation now passes. The version is not marked passed: it played 1 run and the case set asks for 3.'], $body['notes']);
        $this->assertNull($this->version->fresh()->passedById());
    }

    /** Two quality cases, the first flagged by the judge alone and the second clean, and half of the group enough: a pass. */
    private function passedWithAFlag(): Evaluation
    {
        $set = $this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->cases()['cases'][2], $this->cases()['cases'][3]]]);
        $set['groups']['answering']['threshold'] = 0.5;
        $this->app->make(Plexus::class)->cases('decide', $set);
        $this->app->instance(Caller::class, new FakeCaller(
            $this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'),
            $this->decide('answer', 'A flow of 3 steps is quick.'), $this->judged('clean'),
        ));
        $evaluation = $this->app->make(Evaluator::class)->play($this->version->fresh());
        $this->assertSame('passed', $evaluation->status);

        return $evaluation;
    }

    public function test_an_overrule_and_its_withdrawal_on_an_evaluation_that_passes_either_way_say_it_still_passes(): void
    {
        $this->open();
        $evaluation = $this->passedWithAFlag();
        $result = $evaluation->results()->where('result', '!=', 'pass')->sole();

        $body = $this->overrule($evaluation, $result)->assertOk()->json();
        $this->assertFalse($body['changed']);
        $this->assertSame(['The evaluation still passes.'], $body['notes']);

        $body = $this->withdraw($evaluation, $result)->assertOk()->json();
        $this->assertFalse($body['changed']);
        $this->assertSame(['The evaluation still passes.'], $body['notes']);
    }

    public function test_an_overrule_on_an_evaluation_that_ended_in_an_error_says_it_stays_one(): void
    {
        $this->open();
        $evaluation = $this->flagged();
        // An error whose gate was drawn, as when another play ended in an error.
        $evaluation->update(['status' => 'error']);

        $body = $this->overrule($evaluation->fresh(), $this->play($evaluation))->assertOk()->json();

        $this->assertSame(['id' => $evaluation->getKey(), 'status' => 'error', 'overruled' => 1], $body['evaluation']);
        $this->assertFalse($body['changed']);
        $this->assertSame(['The evaluation ended in an error and stays one.'], $body['notes']);
    }

    public function test_an_overrule_that_does_not_pass_the_evaluation_says_nothing_changed(): void
    {
        $this->open();
        // Two quality cases, each flagged, and every play of the group needed: overruling one leaves the group failing.
        $set = $this->cases(['runs' => 1, 'judge' => self::JUDGE, 'cases' => [$this->cases()['cases'][2], $this->cases()['cases'][3]]]);
        $set['groups']['answering']['threshold'] = 1.0;
        $this->app->make(Plexus::class)->cases('decide', $set);
        $this->app->instance(Caller::class, new FakeCaller(
            $this->decide('answer', 'We build agent flows for Laravel.'), $this->judged('flagged'),
            $this->decide('answer', 'A flow of 3 steps is quick.'), $this->judged('flagged'),
        ));
        $evaluation = $this->app->make(Evaluator::class)->play($this->version->fresh());
        $this->assertSame('failed', $evaluation->status);
        $result = $evaluation->results()->where('checks_passed', true)->orderBy('id')->firstOrFail();

        $body = $this->overrule($evaluation, $result)->assertOk()->json();

        $this->assertSame(['id' => $evaluation->getKey(), 'status' => 'failed', 'overruled' => 1], $body['evaluation']);
        $this->assertFalse($body['changed']);
        $this->assertSame(['The evaluation still does not pass.'], $body['notes']);

        // Its withdrawal leaves it as it was, and says so in the same words.
        $body = $this->withdraw($evaluation, $result)->assertOk()->json();
        $this->assertSame(['id' => $evaluation->getKey(), 'status' => 'failed', 'overruled' => 0], $body['evaluation']);
        $this->assertFalse($body['changed']);
        $this->assertSame(['The evaluation still does not pass.'], $body['notes']);
    }

    public function test_a_second_overrule_of_a_play_is_refused_and_the_gate_is_drawn_once(): void
    {
        $this->open();
        $evaluation = $this->flagged();
        $result = $this->play($evaluation);
        $this->overrule($evaluation, $result, ['note' => 'First.'])->assertOk();
        $after = $this->rows();

        $this->overrule($evaluation, $result, ['note' => 'Second.'])->assertStatus(409)->assertExactJson(['message' => 'That result is already overruled.']);

        $this->assertSame($after, $this->rows());
        $this->assertSame('First.', $result->fresh()->overrule_note);
    }

    public function test_an_overrule_refused_when_its_rules_are_asked_again_under_the_lock_answers_that_refusal(): void
    {
        $this->open();
        $evaluation = $this->flagged();
        $result = $this->play($evaluation);
        // Another tab overrules the play once this request has asked the rules and before its transaction reads the rows.
        $raced = false;
        DB::listen(function (QueryExecuted $query) use (&$raced, $result) {
            if (! $raced && $query->connection->transactionLevel() > 1 && str_contains($query->sql, 'plexus_evaluations')) {
                $raced = true;
                DB::table('plexus_evaluation_results')->where('id', $result->getKey())->update(['overruled_at' => now(), 'overruled_by' => 'bo', 'overrule_note' => 'Other tab.']);
            }
        });

        $this->overrule($evaluation, $result)->assertStatus(409)->assertExactJson(['message' => 'That result is already overruled.']);

        $this->assertTrue($raced);
        // The other tab's write is made on this connection, inside the refused transaction, so it is rolled back with it:
        // what is proved is that this request stored nothing of its own.
        $this->assertNull($result->fresh()->overruled_by);
        $this->assertSame('failed', $evaluation->fresh()->status);
    }

    public function test_each_refused_overrule_answers_its_sentence_before_the_note_is_read_and_changes_nothing(): void
    {
        $this->open();

        foreach ($this->overruleRefusals() as $name => [$make, $sentence]) {
            $evaluation = $this->flagged();
            $result = $this->play($evaluation);
            $make($evaluation, $result);
            $before = $this->rows();

            $this->overrule($evaluation, $result, ['note' => ''])->assertStatus(409)->assertExactJson(['message' => $sentence]);

            $this->assertSame($before, $this->rows(), $name);
        }
    }

    public function test_the_note_is_required_trimmed_and_at_most_two_thousand_characters(): void
    {
        $this->open();
        $evaluation = $this->flagged();
        $result = $this->play($evaluation);
        $before = $this->rows();

        foreach ([['note' => ''], ['note' => "  \n\t "], [], ['note' => 7], ['note' => ['x']], ['note' => null]] as $body) {
            $this->overrule($evaluation, $result, $body)->assertStatus(422)->assertExactJson(['message' => "Say why the judge's flag is set aside."]);
        }
        // JSON that is not an object holds no note.
        foreach (['[]', '"why"', 'null'] as $body) {
            $this->overrule($evaluation, $result, $body)->assertStatus(422)->assertExactJson(['message' => "Say why the judge's flag is set aside."]);
        }
        $this->overrule($evaluation, $result, ['note' => str_repeat('a', 2001)])->assertStatus(422)->assertExactJson(['message' => 'The note is too long: 2000 characters at most.']);
        $this->overrule($evaluation, $result, ['note' => str_repeat('ž', 2001)])->assertStatus(422)->assertExactJson(['message' => 'The note is too long: 2000 characters at most.']);
        $this->assertSame($before, $this->rows());

        // Characters are counted, not bytes, and what is trimmed is not counted.
        $this->overrule($evaluation, $result, ['note' => '  '.str_repeat('ž', 2000).'  '])->assertOk();
        $this->assertSame(str_repeat('ž', 2000), $result->fresh()->overrule_note);
    }

    public function test_with_no_name_to_record_an_overrule_is_refused_with_the_names_sentence_and_nothing_is_stored(): void
    {
        $this->openToAGuest();
        $evaluation = $this->flagged();
        $result = $this->play($evaluation);
        $before = $this->rows();

        $this->overrule($evaluation, $result)->assertStatus(409)->assertExactJson(['message' => self::NO_NAME]);
        // Before the note is asked for.
        $this->overrule($evaluation, $result, ['note' => ''])->assertStatus(409)->assertExactJson(['message' => self::NO_NAME]);
        // A rule's refusal comes first.
        $result->update(['result' => 'pass']);
        $this->overrule($evaluation, $result)->assertStatus(409)->assertExactJson(['message' => 'That result passed; there is nothing to overrule.']);
        $result->update(['result' => 'warn']);

        $this->assertSame($before, $this->rows());
    }

    public function test_an_overrule_needs_the_ability_to_overrule_the_token_a_play_and_a_json_body(): void
    {
        $evaluation = $this->flagged();
        $result = $this->play($evaluation);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => true);
        Gate::define('activatePlexus', fn (?Authenticatable $user) => true);
        $this->actingAs(new GenericUser(['id' => 7, 'email' => 'ada@example.com']));

        $this->overrule($evaluation, $result)->assertForbidden();
        // Asked before anything is looked for or read.
        $this->overrule('999', 'abc', 'x=1', 'text/plain')->assertForbidden();
        Gate::define('overrulePlexusJudge', fn (?Authenticatable $user) => false);
        $this->overrule($evaluation, $result)->assertForbidden();

        Gate::define('overrulePlexusJudge', fn (?Authenticatable $user) => true);
        foreach ([[$this->flagged(), $result], [$evaluation, '99999'], [$evaluation, 'abc'], ['99999', $result], ['abc', $result], [$evaluation, '99999999999999999999999']] as [$one, $play]) {
            $this->overrule($one, $play)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
        // The play is looked for before the body is.
        $this->overrule('99999', $result, 'note=x', 'text/plain')->assertNotFound();
        $this->overrule($evaluation, $result, 'note=x', 'text/plain')->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']);
        // A body has no bound: only the note, which is empty, is refused.
        $this->overrule($evaluation, $result, str_repeat(' ', 262145).'{"note":""}')->assertStatus(422);

        $this->app['env'] = 'production';
        $this->overrule($evaluation, $result)->assertStatus(419);

        $this->assertNull($result->fresh()->overruled_at);
        $this->assertSame('failed', $evaluation->fresh()->status);
    }

    /** A withdrawal: no body, unless one is given. */
    private function withdraw(Evaluation|string $evaluation, EvaluationResult|string $result, string $body = '', ?string $type = null)
    {
        $server = ['HTTP_ACCEPT' => 'application/json'] + ($type === null ? [] : ['CONTENT_TYPE' => $type]);

        return $this->call('DELETE', $this->address($evaluation, $result), [], [], [], $server, $body);
    }

    public function test_a_name_sent_in_the_body_is_never_who_is_recorded(): void
    {
        $this->open();
        $evaluation = $this->flagged();

        $this->overrule($evaluation, $this->play($evaluation), ['note' => 'Fine.', 'by' => 'mallory'])->assertOk();
        $this->assertSame('ada@example.com', $this->play($evaluation)->overruled_by, 'Who overruled is the reader, not what the page sent.');

        $this->withdraw($evaluation, $this->play($evaluation), json_encode(['by' => 'mallory']), 'application/json')->assertOk();
        $this->assertSame('ada@example.com', $this->play($evaluation)->overrule_history[0]['withdrawn_by'], 'Who withdrew is the reader, not what the page sent.');
    }

    public function test_a_withdrawal_fails_the_evaluation_makes_the_version_a_draft_again_and_keeps_the_overrule_in_the_plays_history(): void
    {
        $this->open();
        $evaluation = $this->flagged();
        $this->travelTo('2026-12-01 09:00:00');
        $result = $this->overruled($evaluation);
        $this->assertSame('passed', $this->version->fresh()->state);
        $this->travelTo('2026-12-03 09:00:00');
        $foreseen = $this->foresee($evaluation, $result)->json();

        $body = $this->withdraw($evaluation, $result)->assertOk()->json();

        $this->assertSame(['result', 'evaluation', 'changed', 'notes'], array_keys($body));
        $this->assertSame($this->resultRead($evaluation, $result), $body['result']);
        $this->assertNull($body['result']['overruled']);
        $this->assertSame('judge', $body['result']['mark']);
        $this->assertSame([[
            'by' => 'gedas', 'at' => '2026-12-01T09:00:00+00:00', 'note' => 'The documents do say it.',
            'withdrawn_by' => 'ada@example.com', 'withdrawn_at' => '2026-12-03T09:00:00+00:00',
        ]], $body['result']['overrule_history']);
        $this->assertSame(['id' => $evaluation->getKey(), 'status' => 'failed', 'overruled' => 0], $body['evaluation']);
        $this->assertTrue($body['changed']);
        $this->assertSame(['The evaluation no longer passes. The version was passed and is a draft again: its latest evaluation failed.'], $body['notes']);

        $this->assertEquals($foreseen['gate']['after'], $this->getJson('/plexus/api/evaluations/'.$evaluation->getKey())->json('evaluation.gate'));
        $this->assertSame('failed', $evaluation->fresh()->status);
        $this->assertSame('draft', $this->version->fresh()->state);
    }

    public function test_a_withdrawal_under_the_active_version_leaves_it_active_and_says_so(): void
    {
        $this->open();
        $evaluation = $this->flagged();
        $result = $this->overruled($evaluation);
        $this->version->fresh()->activate();

        $body = $this->withdraw($evaluation, $result)->assertOk()->json();

        $this->assertSame(["The evaluation no longer passes. The active version's latest evaluation failed; it stays active, and once retired it needs a new pass."], $body['notes']);
        $this->assertSame('active', $this->version->fresh()->state);
    }

    public function test_a_withdrawal_whose_versions_mark_follows_another_evaluation_says_only_that_the_evaluation_no_longer_passes(): void
    {
        $this->open();
        $first = $this->flagged();
        $result = $this->overruled($first);
        $this->travelTo('2026-12-01 11:00:00');
        $second = $this->flagged();

        $body = $this->withdraw($first, $result)->assertOk()->json();

        $this->assertTrue($body['changed']);
        // The version's mark follows the later failure: the withdrawal changes nothing of it, and nothing more is said.
        $this->assertSame(['The evaluation no longer passes.'], $body['notes']);
        $this->assertSame('failed', $second->fresh()->status);
        $this->assertNull($this->version->fresh()->passedById());
    }

    public function test_a_withdrawal_with_a_json_body_goes_on_and_one_of_another_type_is_refused(): void
    {
        $this->open();
        $evaluation = $this->flagged();
        $result = $this->overruled($evaluation);

        $this->withdraw($evaluation, $result, 'x=1', 'text/plain')->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']);
        $this->assertNotNull($result->fresh()->overruled_at);
        // A body that is JSON is not read.
        $this->withdraw($evaluation, $result, '{"note": "ignored"}', 'application/json')->assertOk();
        $this->assertNull($result->fresh()->overruled_at);
    }

    public function test_each_refused_withdrawal_answers_its_sentence_and_changes_nothing(): void
    {
        $this->open();
        $evaluation = $this->flagged();
        $before = $this->rows();
        $this->withdraw($evaluation, $this->play($evaluation))->assertStatus(409)->assertExactJson(['message' => 'That result is not overruled; there is nothing to withdraw.']);
        $this->assertSame($before, $this->rows());

        $refusals = [
            'running' => [fn (Evaluation $e) => $e->update(['status' => 'running']), 'The evaluation is still running; wait until it has finished.'],
            'imported' => [fn (Evaluation $e) => $e->update(['imported' => true]), 'This evaluation was played elsewhere: its overrules came with it and are not withdrawn here.'],
            'replaced' => [fn (Evaluation $e) => $e->update(['cases_hash' => str_repeat('0', 64)]), 'This evaluation played a case set that has since been replaced.'],
        ];
        foreach ($refusals as $name => [$make, $sentence]) {
            $evaluation = $this->flagged();
            $result = $this->overruled($evaluation);
            $make($evaluation);
            $before = $this->rows();

            $this->withdraw($evaluation, $result)->assertStatus(409)->assertExactJson(['message' => $sentence]);

            $this->assertSame($before, $this->rows(), $name);
        }
    }

    public function test_a_second_withdrawal_is_refused_and_the_history_holds_one_entry(): void
    {
        $this->open();
        $evaluation = $this->flagged();
        $result = $this->overruled($evaluation);
        $this->withdraw($evaluation, $result)->assertOk();
        $after = $this->rows();

        $this->withdraw($evaluation, $result)->assertStatus(409)->assertExactJson(['message' => 'That result is not overruled; there is nothing to withdraw.']);

        $this->assertSame($after, $this->rows());
        $this->assertCount(1, $result->fresh()->overrule_history);
    }

    public function test_with_no_name_to_record_a_withdrawal_is_refused_with_its_sentence_and_nothing_changes(): void
    {
        $this->openToAGuest();
        $evaluation = $this->flagged();
        $result = $this->overruled($evaluation);
        $before = $this->rows();

        $this->withdraw($evaluation, $result)->assertStatus(409)->assertExactJson(['message' => self::NO_NAME_TO_WITHDRAW]);
        // A rule's refusal comes first.
        $evaluation->update(['imported' => true]);
        $this->withdraw($evaluation, $result)->assertStatus(409)->assertExactJson(['message' => 'This evaluation was played elsewhere: its overrules came with it and are not withdrawn here.']);
        $evaluation->update(['imported' => false]);

        $this->assertSame($before, $this->rows());
    }

    public function test_a_withdrawal_needs_the_ability_to_overrule_the_token_and_a_play(): void
    {
        $evaluation = $this->flagged();
        $result = $this->overruled($evaluation);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => true);
        Gate::define('activatePlexus', fn (?Authenticatable $user) => true);
        $this->actingAs(new GenericUser(['id' => 7, 'email' => 'ada@example.com']));

        $this->withdraw($evaluation, $result)->assertForbidden();
        $this->withdraw('999', 'abc', 'x=1', 'text/plain')->assertForbidden();
        Gate::define('overrulePlexusJudge', fn (?Authenticatable $user) => false);
        $this->withdraw($evaluation, $result)->assertForbidden();

        Gate::define('overrulePlexusJudge', fn (?Authenticatable $user) => true);
        foreach ([[$this->flagged(), $result], [$evaluation, '99999'], [$evaluation, 'abc'], ['99999', $result], ['abc', $result], [$evaluation, '99999999999999999999999']] as [$one, $play]) {
            $this->withdraw($one, $play)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
        // The play is looked for before the body is.
        $this->withdraw('99999', $result, 'x=1', 'text/plain')->assertNotFound();

        $this->app['env'] = 'production';
        $this->withdraw($evaluation, $result)->assertStatus(419);

        $this->assertNotNull($result->fresh()->overruled_at);
        $this->assertSame('passed', $evaluation->fresh()->status);
    }
}
