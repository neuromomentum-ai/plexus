<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Evaluation\Overruling;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Exceptions\WaitAnswered;
use NeuroMomentum\Plexus\Http\Controllers\WaitsController;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\ApprovalFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** Answering a wait and stopping a waiting run over the dashboard's API, behind the gate `approvePlexus`. */
class AnswerEndpointTest extends TestCase
{
    use ApprovalFlow;
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');
        $this->freezeSecond();
        Bus::fake([ResumeRun::class]);
    }

    private function waiting(bool $approving = true): Run
    {
        $approving && Gate::define('approvePlexus', fn (?Authenticatable $user) => true);
        $this->fake($this->drafted('Draft one.'));
        $this->news();
        $run = $this->app->make(Plexus::class)->run('news', ['text' => 'Hi']);
        $this->assertSame('waiting', $run->status);

        return $run;
    }

    private function waitOfRun(Run $run): Wait
    {
        return Wait::query()->where('run_id', $run->getKey())->sole();
    }

    private function answerUri(Wait $wait): string
    {
        return "/plexus/api/waits/{$wait->getKey()}/answer";
    }

    private function stopUri(Run $run): string
    {
        return "/plexus/api/runs/{$run->getKey()}/stop";
    }

    // Fails without: plexus.can:approvePlexus on both routes, asked before the row is looked for.
    public function test_one_without_the_ability_is_refused_and_nothing_is_written(): void
    {
        $run = $this->waiting(approving: false);
        $wait = $this->waitOfRun($run);
        // Outside `local`, with the check against forged requests let through, so the gate is what answers.
        $this->app['env'] = 'production';
        $this->withoutMiddleware(['Illuminate\Foundation\Http\Middleware\ValidateCsrfToken', 'Illuminate\Foundation\Http\Middleware\PreventRequestForgery']);

        $others = ['changePlexus', 'editPlexus', 'exportPlexus', 'overrulePlexusJudge', 'activatePlexus', 'evaluatePlexus', 'runPlexus', 'triggerPlexus', 'fencePlexus', 'casePlexus', 'configurePlexus'];
        $states = [
            'undefined' => fn () => null,
            'refused' => fn () => Gate::define('approvePlexus', fn (?Authenticatable $user) => false),
            'every other gate allowed' => function () use ($others) {
                foreach ($others as $other) {
                    Gate::define($other, fn (?Authenticatable $user) => true);
                }
            },
        ];
        foreach ($states as $state => $arrange) {
            $arrange();
            foreach ([$wait->getKey(), 999999] as $id) {
                $this->postJson("/plexus/api/waits/{$id}/answer", ['answer' => 'yes'])->assertForbidden();
            }
            foreach ([$run->getKey(), 999999] as $id) {
                $this->postJson("/plexus/api/runs/{$id}/stop", ['note' => 'No.'])->assertForbidden();
            }
            $this->assertNull($wait->fresh()->answer, $state);
            $this->assertSame('waiting', $run->fresh()->status, $state);
        }
        Bus::assertNothingDispatched();
    }

    // Fails without: the run answered as its page reads it, with who answered and the reader's `can`.
    public function test_a_yes_is_answered_with_the_run_as_its_page_reads_it(): void
    {
        $run = $this->waiting();

        $response = $this->postJson($this->answerUri($this->waitOfRun($run)), ['answer' => 'yes', 'note' => 'Fine.', 'by' => 'mallory', 'answered_by' => 'mallory'])->assertOk();

        $this->assertSame(['waiting', 'yes', 'ada@example.com', true], [
            $response->json('run.status'), $response->json('run.waits.0.answer'), $response->json('run.waits.0.answered_by'), $response->json('can.approve'),
        ]);
        $this->assertSame($run->getKey(), $response->json('run.id'));
        $this->assertArrayNotHasKey('context', $response->json('run.waits.0'));
        Bus::assertDispatchedTimes(ResumeRun::class, 1);
    }

    // Fails without: every refusal of the body made before anything is written, each in its own sentence.
    public function test_the_body_is_checked_before_anything_is_written(): void
    {
        $wait = $this->waitOfRun($this->waiting());
        $uri = $this->answerUri($wait);

        $this->call('POST', $uri, [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'yes')->assertStatus(415);
        $this->postJson($uri, [])->assertStatus(422)->assertJsonPath('message', 'The body must be a JSON object.');
        foreach ([
            [['answer' => 'maybe'], 'answer must be yes or no.'],
            [['answer' => true], 'answer must be yes or no.'],
            [['answer' => 'no', 'note' => 5], 'note must be text.'],
            [['answer' => 'no'], Wait::NO_NOTE],
            [['answer' => 'yes', 'note' => str_repeat('a', 2001)], Overruling::NOTE_TOO_LONG],
        ] as [$body, $sentence]) {
            $this->postJson($uri, $body)->assertStatus(422)->assertJsonPath('message', $sentence);
        }

        $this->assertNull($wait->fresh()->answer);
        Bus::assertNothingDispatched();
    }

    // Fails without: the listener's throw reported by the stop, so an InvalidArgumentException of it is no 409 for a run that is stopped.
    public function test_a_listener_that_throws_does_not_turn_a_stop_into_a_refusal(): void
    {
        $run = $this->waiting();
        Event::listen(RunEnded::class, fn () => throw new \InvalidArgumentException('The listener broke.'));
        Exceptions::fake();

        $this->call('POST', $this->stopUri($run))->assertOk()->assertJsonPath('run.failure', 'stopped');
    }

    // Fails without: the 409 for a name that cannot be read, in the sentence of each route.
    public function test_an_answer_that_names_nobody_is_refused(): void
    {
        $run = $this->waiting();
        $wait = $this->waitOfRun($run);
        $this->app->make(Plexus::class)->actor(fn () => null);

        $this->postJson($this->answerUri($wait), ['answer' => 'yes'])->assertStatus(409)->assertJsonPath('message', WaitsController::NO_NAME);
        $this->call('POST', $this->stopUri($run))->assertStatus(409)->assertJsonPath('message', WaitsController::NO_NAME_TO_STOP);

        $this->assertNull($wait->fresh()->answer);
        $this->assertSame('waiting', $run->fresh()->status);
    }

    // Fails without: the conditional write's refusal said, not swallowed.
    public function test_an_answered_wait_is_refused_with_who_and_when(): void
    {
        $run = $this->waiting();
        $wait = $this->waitOfRun($run);
        $this->postJson($this->answerUri($wait), ['answer' => 'yes'])->assertOk();

        $this->postJson($this->answerUri($wait), ['answer' => 'no', 'note' => 'Changed my mind.'])
            ->assertStatus(409)
            ->assertExactJson([
                'message' => WaitAnswered::of($wait->fresh())->getMessage(),
                'answer' => 'yes',
                'by' => 'ada@example.com',
                'at' => now()->utc()->toIso8601String(),
            ]);

        $this->postJson($this->answerUri($wait), ['answer' => 'yes'])->assertOk();
        Bus::assertDispatchedTimes(ResumeRun::class, 1);

        $this->later();
        $later = $this->app->make(Plexus::class)->run('later', []);
        $this->postJson($this->answerUri($this->waitOfRun($later)), ['answer' => 'yes'])
            ->assertStatus(409)->assertJsonPath('message', Wait::NOT_A_PERSONS);

        $this->postJson('/plexus/api/waits/abc/answer', ['answer' => 'yes'])->assertNotFound();
        $this->postJson('/plexus/api/waits/999999/answer', ['answer' => 'yes'])->assertNotFound();
    }

    // Fails without: a stop that closes the wait `stopped`, and a second one refused as the run no longer waits.
    public function test_a_stop_fails_the_run_and_a_second_is_refused(): void
    {
        $run = $this->waiting();

        $this->postJson($this->stopUri($run), ['note' => 'Not now.'])
            ->assertOk()
            ->assertJsonPath('run.status', 'failed')
            ->assertJsonPath('run.failure', 'stopped')
            ->assertJsonPath('run.error', Wait::stoppedBy('ada@example.com'))
            ->assertJsonPath('run.waits.0.answer', 'stopped')
            ->assertJsonPath('can.approve', true);

        $this->call('POST', $this->stopUri($run))->assertStatus(409)->assertJsonPath('message', Wait::NOT_WAITING);

        $this->call('POST', '/plexus/api/runs/999999/stop')->assertNotFound();
        $this->call('POST', '/plexus/api/runs/abc/stop')->assertNotFound();
    }

    // Fails without: the stop's body being optional, an empty one meaning no note, and one that is not JSON refused.
    public function test_a_stop_needs_no_body_and_a_body_that_is_sent_is_checked(): void
    {
        $run = $this->waiting();

        $this->call('POST', $this->stopUri($run), [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'stop')->assertStatus(415);
        $this->postJson($this->stopUri($run), ['note' => 5])->assertStatus(422)->assertJsonPath('message', 'note must be text.');
        $this->postJson($this->stopUri($run), ['note' => str_repeat('a', 2001)])->assertStatus(422)->assertJsonPath('message', Overruling::NOTE_TOO_LONG);
        $this->assertSame('waiting', $run->fresh()->status);

        $this->call('POST', $this->stopUri($run))->assertOk()->assertJsonPath('run.failure', 'stopped');
        $this->assertNull($this->waitOfRun($run)->note);
    }

    // Fails without: a stop of a run whose wait was answered and not yet taken on, which keeps the answer.
    public function test_a_stop_after_a_yes_not_yet_taken_on_keeps_the_answer(): void
    {
        $run = $this->waiting();
        $this->postJson($this->answerUri($this->waitOfRun($run)), ['answer' => 'yes'])->assertOk();

        $this->postJson($this->stopUri($run), ['note' => 'Too late.'])
            ->assertOk()
            ->assertJsonPath('run.failure', 'stopped')
            ->assertJsonPath('run.waits.0.answer', 'yes');

        $this->call('POST', $this->stopUri($run))->assertStatus(409)->assertJsonPath('message', Wait::NOT_WAITING);
    }

    // Fails without: the wait a stop names held against the run's latest, so a page of an earlier round cannot stop a later one.
    public function test_a_stop_that_names_an_earlier_wait_is_refused_with_what_closed_it(): void
    {
        $run = $this->waiting();
        $first = $this->waitOfRun($run);
        $first->forceFill(['answer' => 'no', 'note' => 'Shorter.', 'answered_by' => 'bob@example.com', 'answered_at' => now(), 'resumed_at' => now()])->save();
        $second = $first->replicate()->forceFill(['round' => 2, 'answer' => null, 'note' => null, 'answered_by' => null, 'answered_at' => null, 'resumed_at' => null]);
        $second->save();

        $this->postJson($this->stopUri($run), ['wait' => $first->getKey(), 'note' => 'Not now.'])
            ->assertStatus(409)
            ->assertExactJson([
                'message' => WaitAnswered::of($first->fresh())->getMessage(),
                'answer' => 'no',
                'by' => 'bob@example.com',
                'at' => now()->utc()->toIso8601String(),
            ]);
        $this->assertSame(['waiting', null], [$run->fresh()->status, $second->fresh()->answer]);

        $this->postJson($this->stopUri($run), ['wait' => $second->getKey(), 'note' => 'Not now.'])->assertOk()->assertJsonPath('run.failure', 'stopped');
        $this->assertSame(['stopped', 'Not now.'], [$second->fresh()->answer, $second->fresh()->note]);
    }

    // Fails without: the 409 of a stop that names a wait whose answer was written between the read of the wait and the check, which says who answered and what.
    public function test_a_stop_names_the_answer_written_between_its_read_and_its_check(): void
    {
        $run = $this->waiting();
        $first = $this->waitOfRun($run);
        $second = $first->replicate()->forceFill(['round' => 2]);
        $second->save();

        $closed = false;
        DB::listen(function ($query) use (&$closed, $first) {
            if (! $closed && str_contains($query->sql, 'exists') && str_contains($query->sql, 'plexus_waits')) {
                $closed = true;
                DB::table('plexus_waits')->where('id', $first->getKey())->update(['answer' => 'no', 'note' => 'Shorter.', 'answered_by' => 'bob@example.com', 'answered_at' => now(), 'resumed_at' => now()]);
            }
        });

        $this->postJson($this->stopUri($run), ['wait' => $first->getKey()])
            ->assertStatus(409)
            ->assertJsonPath('answer', 'no')
            ->assertJsonPath('by', 'bob@example.com')
            ->assertJsonPath('at', now()->utc()->toIso8601String());
        $this->assertTrue($closed);
    }

    // Fails without: a wait that is no id, or none of this run's, refused and never read as a stop of the latest.
    public function test_a_stop_is_refused_for_a_wait_that_is_none_of_the_runs(): void
    {
        $run = $this->waiting();
        $this->later();
        $other = $this->app->make(Plexus::class)->run('later', []);

        foreach ([null, '7', 7.5, true, [7]] as $wait) {
            $this->postJson($this->stopUri($run), ['wait' => $wait])->assertStatus(422)->assertJsonPath('message', "wait must be a wait's id.");
        }
        foreach ([999999, $this->waitOfRun($other)->getKey()] as $wait) {
            $this->postJson($this->stopUri($run), ['wait' => $wait])->assertNotFound();
        }

        $this->assertSame(['waiting', 'waiting'], [$run->fresh()->status, $other->fresh()->status]);
    }
}
