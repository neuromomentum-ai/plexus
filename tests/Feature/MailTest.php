<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Mockery;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\MailTrigger;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\Support\WithoutChainMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Triggers\Fired;
use RuntimeException;
use Throwable;

/** What a mail that the application hands over with received() starts, and what it is answered with. */
class MailTest extends TestCase
{
    use ListeningFlow;
    use RefreshDatabase;
    use WithoutChainMigration;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    /** Puts a real queue of the driver in the place of the faked one. Called after the flows are made. */
    private function queueOf(string $driver): void
    {
        $this->app->forgetInstance('queue');
        Queue::clearResolvedInstance('queue');
        config(['queue.connections.of-the-test' => ['driver' => $driver], 'plexus.queue.connection' => 'of-the-test']);
    }

    /**
     * @param  list<Run>  $runs
     * @return list<int>
     */
    private static function ids(array $runs): array
    {
        return array_map(fn (Run $run) => $run->getKey(), $runs);
    }

    // Fails without: received() handing the mail to the step of a firing, which answers the run of each flow
    public function test_a_mail_starts_a_run_of_each_flow_that_listens(): void
    {
        $first = $this->listeningToMail();
        $second = $this->listeningToMail(slug: 'second');

        $runs = $this->handOver();

        $this->assertSame([$first->getKey(), $second->getKey()], array_map(fn (Run $run) => $run->flow_id, $runs));
        foreach ($runs as $run) {
            $this->assertSame(
                ['queued', 'mail', 'mailbox:support', 'mail:'.hash('sha256', "support\nm-1")],
                [$run->status, $run->triggered_by, $run->caller, $run->request_key],
            );
            $this->assertSameStored([
                'mailbox' => 'support',
                'fields' => ['from' => 'ann@example.com', 'to' => 'support@example.com', 'subject' => 'Invoice 1042 is wrong', 'text' => 'Hello'],
            ], $run->input);
        }
        $this->assertSame(self::ids($runs), Queue::pushed(RunQueued::class)->map(fn (RunQueued $job) => $job->run)->all());
    }

    // Fails without: the mailbox looked up in the registry before the flows are
    public function test_an_unregistered_mailbox_is_refused(): void
    {
        $this->app->make(Plexus::class)->mailbox('sales');
        $this->flowAt(['type' => 'trigger.mail', 'config' => ['mailbox' => 'sales']], 'on', 'sold');
        $this->app->forgetInstance(Registry::class);
        $this->app->forgetInstance(Plexus::class);

        $this->expectExceptionObject(new InvalidArgumentException('No mailbox sales is registered.'));

        $this->handOver(mailbox: 'sales');
    }

    // Fails without: an empty key refused before a flow is asked
    public function test_a_mail_needs_a_key(): void
    {
        $this->listeningToMail();

        try {
            $this->handOver(key: '');
            $this->fail('A mail with an empty key was taken.');
        } catch (InvalidArgumentException $refused) {
            $this->assertSame('A mail needs a key.', $refused->getMessage());
        }

        $this->assertSame(0, Run::count());
    }

    // Fails without: the table asked for before the listeners are read
    public function test_a_mail_starts_nothing_where_the_listeners_table_is_not_migrated(): void
    {
        $this->app->make(Plexus::class)->mailbox('support');

        $seen = $this->withoutChainMigration(fn () => [$this->handOver(), Run::count()]);

        $this->assertSame([[], 0], $seen);
    }

    // Fails without: ofMail() asking the schema itself, its fault let out, where Listener::migrated() answers no
    public function test_a_schema_that_cannot_be_asked_throws_and_the_mail_can_be_handed_over_again(): void
    {
        Exceptions::fake();
        $this->listeningToMail();
        $this->forgetTheListenersTableSeen();
        $down = true;
        DB::listen(function (QueryExecuted $query) use (&$down) {
            if ($down && (str_contains($query->sql, "'plexus_listeners'") || in_array('plexus_listeners', $query->bindings, true))) {
                throw new RuntimeException('The schema cannot be read.');
            }
        });

        try {
            $this->handOver();
            $this->fail('The fault of the database was not let out.');
        } catch (RuntimeException $fault) {
            $this->assertSame('The schema cannot be read.', $fault->getMessage());
        }
        $down = false;

        $this->assertSame(['queued'], array_map(fn (Run $run) => $run->status, $this->handOver()));
    }

    // Fails without: both checks standing before Listener::migrated() is asked
    public function test_a_wrong_hand_over_is_refused_where_the_listeners_table_is_not_migrated(): void
    {
        $this->app->make(Plexus::class)->mailbox('support');

        $seen = $this->withoutChainMigration(function () {
            $refusals = [];
            foreach ([['m-1', 'sales'], ['', 'support']] as [$key, $mailbox]) {
                try {
                    $this->handOver(key: $key, mailbox: $mailbox);
                } catch (InvalidArgumentException $refused) {
                    $refusals[] = $refused->getMessage();
                }
            }

            return $refusals;
        });

        $this->assertSame(['No mailbox sales is registered.', 'A mail needs a key.'], $seen);
    }

    // Fails without: the key hashed before a run holds it
    public function test_a_long_key_is_taken(): void
    {
        $this->listeningToMail();

        $this->assertCount(1, $this->handOver(key: str_repeat('k', 2000)));
    }

    // Fails without: the mail's key given to QueuedRuns::ask()
    public function test_the_same_mail_handed_over_twice_is_one_run(): void
    {
        $this->listeningToMail();

        $first = $this->handOver();
        $second = $this->handOver();

        $this->assertSame([Run::sole()->getKey()], self::ids($first));
        $this->assertSame(self::ids($first), self::ids($second));
        Queue::assertPushed(RunQueued::class, 1);
    }

    // Fails without: the mailbox's name in the hash of the key, for a flow that listened to one mailbox and then another
    public function test_the_same_key_in_another_mailbox_is_another_mail(): void
    {
        $flow = $this->listeningToMail();
        $this->handOver();
        $this->app->make(Plexus::class)->mailbox('sales');
        $sales = Version::draft($flow, Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.mail', 'config' => ['mailbox' => 'sales']],
            ['id' => 'keep', 'type' => 'keeps'],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'keep']]], $this->app->make(Registry::class)));
        $sales->activate();
        $this->giveMode($sales, 'on');

        $runs = $this->handOver(mailbox: 'sales');

        $this->assertSame(['mailbox:sales'], array_map(fn (Run $run) => $run->caller, $runs));
        $this->assertSame(2, Run::count());
    }

    // Fails without: a run that ended keeping its mail's key
    public function test_a_mail_whose_run_ended_badly_is_answered_with_that_run(): void
    {
        $this->listeningToMail();
        [$failed] = $this->handOver();
        $failed->close(['status' => 'failed', 'failure' => 'error', 'finished_at' => now()], 'queued');

        $again = $this->handOver();
        $this->assertSame([[$failed->getKey(), 'failed']], array_map(fn (Run $run) => [$run->getKey(), $run->status], $again));
        $this->assertSame(1, Run::count());

        $this->assertSame(['queued'], array_map(fn (Run $run) => $run->status, $this->handOver(key: 'm-2')));
        $this->assertSame(2, Run::count());
    }

    // Fails without: the trigger's conditions asked of a mail
    public function test_a_mail_that_meets_no_condition_starts_nothing(): void
    {
        $this->listeningToMail(when: [['field' => 'subject', 'contains' => 'invoice']]);

        $this->assertSame([], $this->handOver(subject: 'Hello'));
        $this->assertCount(1, $this->handOver());
    }

    // Fails without: an empty subject kept as a text, which not_contains holds for
    public function test_an_empty_subject_passes_does_not_contain(): void
    {
        $this->listeningToMail(when: [['field' => 'subject', 'not_contains' => 'out of office']]);

        $this->assertCount(1, $this->handOver(subject: ''));
    }

    // Fails without: the step answering nothing for a trigger that is on trial or off
    public function test_a_trigger_on_trial_or_off_adds_no_run(): void
    {
        $on = $this->listeningToMail();
        $this->listeningToMail(mode: 'trial', slug: 'watching');
        $this->listeningToMail(mode: 'off', slug: 'silent');

        $this->assertSame([$on->getKey()], array_map(fn (Run $run) => $run->flow_id, $this->handOver()));
        $this->assertSame([1, 1], [Run::count(), Firing::count()]);
    }

    // Fails without: Worker::works() asked of a firing that carries no key alone
    public function test_a_mail_is_asked_for_where_no_worker_takes_queued_runs(): void
    {
        $this->listening();
        $this->listeningToMail();
        $this->queueOf('sync');

        Order::create(['status' => 'open', 'total' => 1]);
        [$run] = $this->handOver();

        $this->assertSame(['done', 'Kept.'], [$run->status, $run->output['text']]);
        $this->assertSame([$run->getKey()], self::ids(Run::all()->all()), 'The saved record started no run.');
    }

    // Fails without: whileHandling() around the step, which hears a save of the run it plays and none of the asking's own
    public function test_on_sync_a_record_the_mails_run_saves_is_still_heard(): void
    {
        $this->listening(mode: 'trial');
        $this->listeningToMail();
        $this->theNodeDoes(fn () => Order::create(['status' => 'played', 'total' => 1]));
        $this->queueOf('sync');
        Run::created(fn () => Order::create(['status' => 'asked', 'total' => 1]));

        [$run] = $this->handOver();

        $this->assertSame(['asked', 'played'], Order::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame([['played', $run->getKey()]], Firing::all()->map(fn (Firing $firing) => [$firing->input['fields']['status'], (int) $firing->origin_run_id])->all());
    }

    // Fails without: a run that fails as it plays inside the call leaving the flows after it asked
    public function test_on_sync_the_second_flow_is_asked_though_the_first_run_failed(): void
    {
        $first = $this->listeningToMail();
        $second = $this->listeningToMail(slug: 'second');
        $plays = 0;
        $this->theNodeDoes(function () use (&$plays) {
            if (++$plays === 1) {
                throw new RuntimeException('The first one fails.');
            }
        });
        $this->queueOf('sync');

        $this->assertSame(
            [[$first->getKey(), 'failed'], [$second->getKey(), 'done']],
            array_map(fn (Run $run) => [$run->flow_id, $run->status], $this->handOver()),
        );
    }

    // Fails without: each run read again once every flow was asked
    public function test_a_run_is_answered_as_it_stands_once_every_flow_was_asked(): void
    {
        $this->listeningToMail();
        $this->listeningToMail(slug: 'second');
        Run::created(fn (Run $run) => Run::query()->where('id', '<', $run->getKey())->update(['status' => 'done']));

        $this->assertSame(['done', 'queued'], array_map(fn (Run $run) => $run->status, $this->handOver()));
    }

    // Fails without: a run that is gone left out as the runs are read again, and the model that made its run kept
    public function test_a_run_gone_before_it_is_read_again_is_left_out_of_the_answer(): void
    {
        $this->listeningToMail();
        $second = $this->listeningToMail(slug: 'second');
        Run::created(fn (Run $run) => Run::query()->where('id', '<', $run->getKey())->delete());

        $runs = $this->handOver();

        $this->assertSame([[$second->getKey(), true]], array_map(fn (Run $run) => [$run->flow_id, $run->wasRecentlyCreated], $runs));
    }

    // Fails without: a mail asked for on a queue that drops the job, as Plexus::queue() asks there
    public function test_a_null_driver_leaves_the_run_queued_with_its_key(): void
    {
        $this->listeningToMail();
        $this->queueOf('null');

        [$run] = $this->handOver();

        $this->assertSame('queued', $run->status);
        $this->assertSame([$run->getKey()], self::ids($this->handOver()));
    }

    // Fails without: the catch around each listening flow, and the run of a refused hand-over keeping the mail's key
    public function test_a_flow_whose_asking_throws_is_reported_and_the_others_are_asked(): void
    {
        Exceptions::fake();
        $first = $this->listeningToMail();
        $second = $this->listeningToMail(slug: 'second');
        $jobs = 0;
        $bus = Mockery::mock(Dispatcher::class);
        $bus->shouldReceive('dispatch')->twice()->andReturnUsing(function () use (&$jobs) {
            if (++$jobs === 1) {
                throw new RuntimeException('The queue is down.');
            }
        });
        $this->app->instance(Dispatcher::class, $bus);

        $runs = $this->handOver();

        $this->assertSame(['The queue is down.'], array_map(fn (Throwable $fault) => $fault->getMessage(), Exceptions::reported()));
        $this->assertSame([$second->getKey()], array_map(fn (Run $run) => $run->flow_id, $runs));
        $this->assertSame(
            [[$first->getKey(), 'failed', RunFailure::QUEUE], [$second->getKey(), 'queued', null]],
            array_map(fn (Run $run) => [$run->flow_id, $run->status, $run->failure], $this->handOver()),
        );
    }

    // Fails without: #[\SensitiveParameter] on what received() is given and on what it hands on
    public function test_a_fault_reported_while_a_mail_is_asked_for_holds_no_text_of_it_in_its_trace(): void
    {
        Exceptions::fake();
        $this->listeningToMail();
        $bus = Mockery::mock(Dispatcher::class);
        $bus->shouldReceive('dispatch')->andThrow(new RuntimeException('The queue is down.'));
        $this->app->instance(Dispatcher::class, $bus);
        $ignored = ini_set('zend.exception_ignore_args', '0');
        try {
            Run::created(fn () => report(new RuntimeException('A listener.')));
            $this->app->make(Plexus::class)->received('support', 'MAIL-4711', 'MAIL-4711', 'MAIL-4711', 'MAIL-4711', 'MAIL-4711');
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignored);
        }

        $this->assertCount(2, Exceptions::reported());
        $calls = array_filter(Exceptions::reported()[0]->getTrace(), fn (array $call) => str_starts_with($call['class'] ?? '', 'NeuroMomentum\\Plexus\\') && ! str_contains($call['class'], '\\Tests\\'));
        $given = array_filter(array_merge(...array_column($calls, 'args')), fn (mixed $value) => is_string($value) || is_array($value) || $value instanceof Fired);
        $this->assertContains('support', $given, 'The trace holds the arguments.');
        $this->assertStringNotContainsString('MAIL-4711', json_encode(array_values($given), JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    // Fails without: ask() storing a keyed mail's refusal under the minute's key, which leaves the mail's own key free
    public function test_mails_refused_for_one_reason_in_one_minute_answer_the_first_refused_run(): void
    {
        $this->travelTo('2026-12-13 08:00:20');
        $this->oneAnHour($this->listeningToMail());
        $this->handOver(key: 'm-0');

        [$first] = $this->handOver(subject: 'The first mail');
        [$second] = $this->handOver(key: 'm-2', subject: 'The second mail');

        $this->assertSame(['refused', $first->getKey(), 'The first mail'], [$first->status, $second->getKey(), $second->input['fields']['subject']]);
        $this->assertSame(0, Run::query()->whereIn('request_key', ['mail:'.hash('sha256', "support\nm-1"), 'mail:'.hash('sha256', "support\nm-2")])->count());

        $this->travel(61)->minutes();
        [$run] = $this->handOver(key: 'm-2');

        $this->assertSame(['queued', 'mail:'.hash('sha256', "support\nm-2")], [$run->status, $run->request_key]);
    }

    // Fails without: the minute in the key a refused run is stored under
    public function test_a_refusal_in_the_next_minute_is_a_new_run(): void
    {
        $this->travelTo('2026-12-13 08:00:20');
        $this->oneAnHour($this->listeningToMail());
        $this->handOver(key: 'm-0');
        [$first] = $this->handOver();

        $this->travel(1)->minutes();
        [$second] = $this->handOver(key: 'm-2');

        $this->assertSame(['refused', 'refused'], [$first->status, $second->status]);
        $this->assertNotSame($first->getKey(), $second->getKey());
    }

    // Fails without: record() looking for a mail's kept firing, by its hashed key, before it keeps one
    public function test_a_mail_on_trial_is_kept_once(): void
    {
        $flow = $this->listeningToMail(mode: 'trial');

        $first = $this->handOver();
        $this->travel(2)->hours();

        $this->assertSame([[], []], [$first, $this->handOver()]);
        $this->assertSame([['trial', 'mail:'.hash('sha256', "support\nm-1")]], Firing::all()->map(fn (Firing $firing) => [$firing->state, $firing->subject])->all());
        $this->assertSame(1, Listener::query()->where('flow_id', $flow->getKey())->sole()->watched);
    }

    // Fails without: the hashed key among what record() looks a kept mail up by
    public function test_two_mails_on_trial_are_two_firings(): void
    {
        $this->listeningToMail(mode: 'trial');

        $this->handOver();
        $this->handOver('m-2');

        $this->assertSame(2, Firing::count());
    }

    // Fails without: received() asking, after the mailbox's check, whether withoutTriggers() silences it
    public function test_without_triggers_silences_a_mail(): void
    {
        $this->listeningToMail();
        $this->listeningToMail(mode: 'trial', slug: 'watching');
        $plexus = $this->app->make(Plexus::class);

        $seen = $plexus->withoutTriggers(fn () => [$this->handOver(), Run::count(), Firing::count()]);

        $this->assertSame([[], 0, 0], $seen);
        $this->expectExceptionObject(new InvalidArgumentException('No mailbox sales is registered.'));
        $plexus->withoutTriggers(fn () => $this->handOver(mailbox: 'sales'));
    }

    // Fails without: each of the four fields mended, and the key hashed as it is given
    public function test_invalid_utf8_is_mended_in_each_field(): void
    {
        $this->listeningToMail();
        $bad = "Invoice \xC3\x28";
        $hand = fn () => $this->app->make(Plexus::class)->received('support', $bad, $bad, $bad, $bad, $bad);

        $runs = $hand();

        $stored = Run::sole();
        $this->assertSameStored(['mailbox' => 'support', 'fields' => array_fill_keys(MailTrigger::FIELDS, mb_scrub($bad, 'UTF-8'))], $stored->input);
        $this->assertSame('mail:'.hash('sha256', "support\n{$bad}"), $stored->request_key);
        $this->assertSame(self::ids($runs), self::ids($hand()));
    }
}
