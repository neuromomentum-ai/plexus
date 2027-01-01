<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Engine\Ending;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Mail\MailFailures;
use NeuroMomentum\Plexus\Models\FailureMail;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Queued\HaltedRuns;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Queued\WaitingRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\EndedRuns;
use NeuroMomentum\Plexus\Tests\Support\FailingTransport;
use NeuroMomentum\Plexus\Tests\Support\WithoutFailureMailsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\SentMessage;

/** Which failed runs are mailed, and when; the mails themselves are FailedMailTest's and FailuresMailTest's. */
class MailFailuresTest extends TestCase
{
    use EndedRuns;
    use RefreshDatabase;
    use WithoutFailureMailsMigration;

    private const KEPT = 'Run failed: Kept, at the step send';

    protected function setUp(): void
    {
        parent::setUp();
        config(['plexus.queue.connection' => 'database', 'mail.default' => 'array']);
        config(['plexus.failures.to' => 'editor@example.com, chief@example.com']);
        Queue::fake();
        Exceptions::fake();
        $this->travelTo('2026-12-30 08:00:00');
    }

    /** A run of the version that a schedule or $by puts on the queue. */
    private function asked(Version $version, string $by = StartedBy::SCHEDULE, ?string $caller = null): Run
    {
        $version->flow->update(['active_version_id' => $version->getKey()]);

        return $this->app->make(QueuedRuns::class)->ask($version->flow->fresh(), ['text' => 'hi'], $by, $caller);
    }

    /** asked(), and then played by its job. */
    private function worked(Version $version, string $by = StartedBy::SCHEDULE, ?string $caller = null): Run
    {
        $run = $this->asked($version, $by, $caller);
        $this->app->call([new RunQueued($run->getKey(), 270, time()), 'handle']);

        return $run->fresh();
    }

    /** The edges of a flow that calls at `note` and goes on to $next however the call ended. */
    private function afterTheNote(string $next): array
    {
        return [
            ['from' => 'start', 'port' => 'out', 'to' => 'note'],
            ['from' => 'note', 'port' => 'out', 'to' => $next],
            ['from' => 'note', 'port' => 'failed', 'to' => $next],
            ['from' => 'note', 'port' => 'refused', 'to' => $next],
        ];
    }

    private function failing(string $slug = 'kept'): Version
    {
        return $this->flow(['send' => self::fails()], $slug);
    }

    /** Every mail from now on goes by a transport that throws on its first. */
    private function firstMailFails(): void
    {
        $this->app->make('mail.manager')->extend('failing', fn () => new FailingTransport(failOn: 1));
        config(['mail.default' => 'failing', 'mail.mailers.failing' => ['transport' => 'failing']]);
    }

    /** What `send` does where it fails while $fails is true. */
    private static function failsWhile(bool &$fails): \Closure
    {
        return function () use (&$fails) {
            return $fails ? throw new \RuntimeException('no') : new Outcome('out', []);
        };
    }

    private function sweep(): array
    {
        return $this->app->make(MailFailures::class)->sweep();
    }

    /** @return list<string> the subjects of the mails sent, in order */
    private function sent(): array
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->map(fn (SentMessage $sent) => $sent->getOriginalMessage()->getSubject())->all();
    }

    private function lastText(): string
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getTextBody();
    }

    /** @return list<int> the runs in the table of the last mail */
    private function listed(): array
    {
        preg_match_all('/^(\d+) \| /m', $this->lastText(), $rows);

        return array_map(intval(...), $rows[1]);
    }

    // Fails without: the call in raise(), and the addresses of failures.to
    public function test_a_failed_run_of_a_schedule_is_mailed_to_the_addresses(): void
    {
        $this->worked($this->failing());

        $this->assertSame([self::KEPT], $this->sent());
        $to = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage()->getTo();
        $this->assertSame(
            ['editor@example.com', 'chief@example.com'],
            array_map(fn ($address) => $address->getAddress(), $to),
        );
    }

    // Fails without: a run the code queued told apart from one it played where it asked
    public function test_a_run_the_code_queued_is_mailed_and_one_it_played_is_not(): void
    {
        $this->failing()->activate();
        $this->plexus()->run('kept', ['text' => 'hi']);
        $this->assertSame([], $this->sent());

        $this->worked(Version::query()->sole(), StartedBy::MANUAL);

        $this->assertSame([self::KEPT], $this->sent());
    }

    // Fails without: the call in played(), and the caller judged as a run of its own flow
    public function test_a_called_run_and_then_its_caller_are_each_mailed_under_their_own_flow(): void
    {
        $this->customerNote(does: self::fails());
        $this->worked($this->activated('paid-order-thanks', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'note', 'type' => 'subflow', 'config' => ['flow' => 'customer-note']],
            ['id' => 'thanked', 'type' => 'output', 'config' => ['text' => 'Thanked.']],
            ['id' => 'give_up', 'type' => 'fail'],
        ], [
            ['from' => 'start', 'port' => 'out', 'to' => 'note'],
            ['from' => 'note', 'port' => 'out', 'to' => 'thanked'],
            ['from' => 'note', 'port' => 'failed', 'to' => 'give_up'],
            ['from' => 'note', 'port' => 'refused', 'to' => 'give_up'],
        ]));

        $this->assertSame([
            'Run failed: Customer-note, at the step write',
            'Run failed: Paid-order-thanks, ended by the step give_up',
        ], $this->sent());
    }

    // Fails without: the mail about a called run put off until its caller's ending is written
    public function test_a_slow_mail_about_a_called_run_takes_none_of_its_callers_time(): void
    {
        $this->customerNote(does: self::fails());
        // The interpreter's clock cannot be moved: the mail server takes all of the one second the caller has.
        Event::listen(MessageSending::class, fn () => sleep(1));
        $caller = $this->asked($this->thanks());

        $this->app->make(QueuedRuns::class)->play($caller->getKey(), time(), 1 + QueuedRuns::SLACK_SECONDS);

        $this->assertSame(['done', null], [$caller->fresh()->status, $caller->fresh()->error]);
        $this->assertSame(['Run failed: Customer-note, at the step write'], $this->sent());
    }

    // Fails without: the note of the flow's hour put off with the mail, or a killed worker would silence the flow
    public function test_a_called_runs_failure_is_not_noted_while_its_caller_is_played(): void
    {
        $this->customerNote(does: self::fails());
        $noted = null;
        $looks = function () use (&$noted) {
            $noted = FailureMail::query()->count();

            return new Outcome('out', []);
        };
        $this->app->make(Registry::class)->node(new ClosureNode('looks', $looks));

        $this->worked($this->activated('paid-order-thanks', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'note', 'type' => 'subflow', 'config' => ['flow' => 'customer-note']],
            ['id' => 'look', 'type' => 'looks'],
        ], $this->afterTheNote('look')));

        $this->assertSame([0, 1], [$noted, FailureMail::query()->count()]);
    }

    public static function starts(): array
    {
        return ['a schedule asked for' => [true], 'the code played where it asked' => [false]];
    }

    // Fails without: what was put off sent as the caller's play stops at a wait too, and only then judged
    #[DataProvider('starts')]
    public function test_a_called_run_is_mailed_though_its_caller_then_waits(bool $scheduled): void
    {
        $this->customerNote(does: self::fails());
        $waiting = [];
        Event::listen(MessageSending::class, function () use (&$waiting) {
            $waiting[] = Run::query()->whereNull('origin_run_id')->sole()->status;
        });

        $version = $this->activated('paid-order-thanks', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'note', 'type' => 'subflow', 'config' => ['flow' => 'customer-note']],
            ['id' => 'ask', 'type' => 'approval', 'config' => ['question' => 'Go on without it?', 'show' => 'The note.']],
            ['id' => 'thanked', 'type' => 'output', 'config' => ['text' => 'Thanked.']],
        ], [
            ['from' => 'start', 'port' => 'out', 'to' => 'note'],
            ['from' => 'note', 'port' => 'out', 'to' => 'thanked'],
            ['from' => 'note', 'port' => 'failed', 'to' => 'ask'],
            ['from' => 'note', 'port' => 'refused', 'to' => 'ask'],
            ['from' => 'ask', 'port' => 'yes', 'to' => 'thanked'],
            ['from' => 'ask', 'port' => 'no', 'to' => 'thanked'],
        ]);
        $scheduled ? $this->worked($version) : $this->thank();

        $this->assertSame([['waiting'], ['Run failed: Customer-note, at the step write']], [$waiting, $this->sent()]);
    }

    // Fails without: all that was put off sent as a run is closed amid its play, before the queue kills its worker
    public function test_a_run_given_up_at_its_jobs_timeout_is_mailed_before_its_worker_is_killed(): void
    {
        $this->customerNote(does: self::fails());
        $sent = [];
        $this->app->make(Registry::class)->node(new ClosureNode('hangs', function () use (&$sent) {
            // As the queue's alarm does: it calls failed() on top of the play, and kills the process after it.
            $run = Run::query()->where('triggered_by', StartedBy::SCHEDULE)->sole();
            (new RunQueued($run->getKey(), 270, time()))->failed(null);
            $sent = $this->sent();

            return new Outcome('out', []);
        }));

        $this->worked($this->activated('paid-order-thanks', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'note', 'type' => 'subflow', 'config' => ['flow' => 'customer-note']],
            ['id' => 'hang', 'type' => 'hangs'],
        ], $this->afterTheNote('hang')));

        $this->assertSame(['Run failed: Customer-note, at the step write', 'Run failed: Paid-order-thanks'], $sent);
        $this->assertSame($sent, $this->sent());
    }

    /** @return array<string, array{array<string, mixed>, list<string>}> the step before the call, and its ports */
    public static function jobs(): array
    {
        return [
            'played' => [['type' => 'looks'], ['out']],
            'taken on after a wait' => [
                ['type' => 'approval', 'config' => ['question' => 'Go on?', 'show' => 'The order.']], ['yes', 'no'],
            ],
            'sent on after a failure' => [['type' => 'stumbles'], ['out']],
        ];
    }

    // Fails without: withEnding() around the play and what follows it, in each of the three jobs that play a run
    #[DataProvider('jobs')]
    public function test_the_mail_about_a_called_run_is_sent_after_its_callers_event(array $first, array $ports): void
    {
        $this->customerNote(does: self::fails());
        $stumbles = true;
        $registry = $this->app->make(Registry::class);
        $registry->node(new ClosureNode('looks', fn () => new Outcome('out', [])));
        $registry->node(new ClosureNode('stumbles', self::failsWhile($stumbles)));
        config(['plexus.failures.to' => $first['type'] === 'stumbles' ? null : 'editor@example.com']);
        $told = [];
        Event::listen([RunEnded::class, MessageSending::class], function (object $event) use (&$told) {
            $told[] = $event instanceof RunEnded ? $event->run->flow->slug : 'the mail';
        });

        $caller = $this->worked($this->activated('paid-order-thanks', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'first'] + $first,
            ['id' => 'note', 'type' => 'subflow', 'config' => ['flow' => 'customer-note']],
            ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'The note is tried.']],
        ], [
            ['from' => 'start', 'port' => 'out', 'to' => 'first'],
            ...array_map(fn (string $port) => ['from' => 'first', 'port' => $port, 'to' => 'note'], $ports),
            ['from' => 'note', 'port' => 'out', 'to' => 'end'],
            ['from' => 'note', 'port' => 'failed', 'to' => 'end'],
            ['from' => 'note', 'port' => 'refused', 'to' => 'end'],
        ]));
        if ($caller->status === 'waiting') {
            $this->takenOn($caller);
        }
        if ($caller->status === 'failed') {
            [$stumbles, $told] = [false, []];
            config(['plexus.failures.to' => 'editor@example.com']);
            $this->work($this->sentOn($caller));
        }

        $this->assertSame(['paid-order-thanks', 'the mail'], $told);
    }

    // Fails without: a called run judged by who started its caller
    public function test_a_called_run_is_not_mailed_where_a_person_or_the_code_waits_for_its_caller(): void
    {
        $this->customerNote(does: self::fails());
        $this->worked($this->thanks(), StartedBy::MANUAL, RunNow::caller('ada'));
        $this->thank();

        $called = Run::query()->where('triggered_by', StartedBy::SUBFLOW)->pluck('status')->all();
        $this->assertSame([['failed', 'failed'], []], [$called, $this->sent()]);
    }

    // Fails without: a draft's run that only played read as watched.
    public function test_a_failed_drafts_run_that_only_played_is_not_mailed(): void
    {
        $this->worked($this->failing(), StartedBy::DRAFT, 'editor:Ona');

        $this->assertSame([], $this->sent());
    }

    // Fails without: a draft's run mailed once it has waited, and its own words for who started it.
    public function test_a_failed_drafts_run_that_had_waited_is_mailed_in_words_of_its_own(): void
    {
        $run = $this->worked($this->waits(), StartedBy::DRAFT, 'editor:Ona');
        $this->refusesItsAnswer();

        $this->takenOn($run);

        $this->assertSame(1, count($this->sent()));
        $this->assertStringContainsString("Started by: A draft run from the editor, by Ona\n", $this->lastText());
    }

    // Fails without: a called run judged by whether the run that called it has waited
    public function test_a_called_run_is_mailed_where_its_caller_had_waited_whoever_started_that(): void
    {
        $this->customerNote(does: self::fails());
        $this->activated('paid-order-thanks', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'ask', 'type' => 'approval', 'config' => ['question' => 'Thank them?', 'show' => 'The order.']],
            ['id' => 'note', 'type' => 'subflow', 'config' => ['flow' => 'customer-note']],
            ['id' => 'thanked', 'type' => 'output', 'config' => ['text' => 'Thanked.']],
        ], [
            ['from' => 'start', 'port' => 'out', 'to' => 'ask'],
            ['from' => 'ask', 'port' => 'yes', 'to' => 'note'],
            ['from' => 'ask', 'port' => 'no', 'to' => 'thanked'],
            ...array_slice($this->afterTheNote('thanked'), 1),
        ]);

        $this->takenOn($this->thank());

        $this->assertSame(['Run failed: Customer-note, at the step write'], $this->sent());
    }

    // Fails without: a stop, a refusal and an ending that is done left out
    public function test_a_stopped_a_refused_and_a_done_run_are_not_mailed(): void
    {
        $stopped = $this->plexus()->stop($this->worked($this->waits()), 'bob');
        $done = $this->worked($this->branching(['summarize', 'notify'], ['summarize']));
        $version = $this->failing();
        $version->flow->update(['settings' => ['limits' => [
            ['name' => 'one', 'by' => 'caller', 'max' => 1, 'per_hours' => 1],
        ]]]);
        $ask = fn (): Run => $this->app->make(QueuedRuns::class)
            ->ask($version->flow->fresh(), [], StartedBy::SCHEDULE, 'schedule:a', keepRefused: true);
        $version->activate();
        $ask();
        $refused = $ask();

        $this->assertSame(
            [['failed', 'stopped'], ['done', null], ['refused', 'rate']],
            array_map(fn (Run $run) => [$run->status, $run->failure], [$stopped, $done, $refused]),
        );
        $this->assertSame([], $this->sent());
    }

    // Fails without: the addresses asked for before anything is written or taken
    public function test_with_no_address_nothing_is_sent_noted_or_taken(): void
    {
        config(['plexus.failures.to' => null]);
        $this->worked($version = $this->failing());
        $this->assertSame([0, []], [FailureMail::query()->count(), $this->sent()]);

        config(['plexus.failures.to' => 'editor@example.com']);
        $this->worked($version);
        $this->worked($version);
        $this->travel(61)->minutes();
        config(['plexus.failures.to' => null]);

        $this->assertSame(['sent' => 0, 'fault' => null], $this->sweep());
        $this->assertCount(1, FailureMail::query()->sole()->held);
    }

    // Fails without: FailureMail::migrated() asked first
    public function test_before_the_migration_nothing_is_sent_and_nothing_throws(): void
    {
        $run = $this->withoutFailureMailsMigration(fn () => $this->worked($this->failing()));

        $this->assertSame(['failed', []], [$run->status, $this->sent()]);
        Exceptions::assertNothingReported();
    }

    // Fails without: the wait for the commits of the run's own connection, whatever else is open
    public function test_the_mail_is_sent_once_the_runs_connection_has_committed(): void
    {
        config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        $version = $this->failing();

        DB::transaction(function () use ($version) {
            DB::connection('other')->transaction(fn () => $this->worked($version));
            $this->assertSame([0, []], [FailureMail::query()->count(), $this->sent()]);
        });

        $this->assertSame([self::KEPT], $this->sent());
    }

    // Fails without: the connection the run is on, and not the default one, asked for its open transactions
    public function test_runs_on_a_connection_of_their_own_are_mailed_at_its_commit_and_at_no_others(): void
    {
        config([
            'database.connections.plexus_own' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'plexus.connection' => 'plexus_own',
        ]);
        $this->artisan('migrate', ['--database' => 'plexus_own'])->assertExitCode(0);
        [$kept, $other] = [$this->failing(), $this->failing('other')];

        DB::transaction(function () use ($kept) {
            $this->worked($kept);
            $this->assertSame([self::KEPT], $this->sent(), 'A transaction of the default connection holds it back.');
        });
        DB::connection('plexus_own')->transaction(function () use ($other) {
            $this->worked($other);
            $this->assertCount(1, $this->sent(), 'It is sent before the commit.');
        });

        $this->assertSame([self::KEPT, 'Run failed: Other, at the step send'], $this->sent());
    }

    // Fails without: nothing done where the ending was rolled back
    public function test_a_failure_that_is_rolled_back_is_not_mailed(): void
    {
        $version = $this->failing();
        DB::beginTransaction();
        $this->worked($version);
        DB::rollBack();

        $this->assertSame([0, []], [FailureMail::query()->count(), $this->sent()]);
    }

    // Fails without: the run read again after the commit
    public function test_a_run_that_was_sent_on_before_the_commit_is_not_mailed(): void
    {
        $version = $this->failing();

        $run = DB::transaction(
            fn () => $this->app->make(HaltedRuns::class)->goOn($this->worked($version), 'bob'),
        );

        $this->assertSame(['queued', []], [$run->fresh()->status, $this->sent()]);
        Exceptions::assertNothingReported();
    }

    // Fails without: the catch around the sending, after the hour has begun
    public function test_a_mail_that_cannot_be_sent_is_reported_once_and_changes_nothing_else(): void
    {
        $this->firstMailFails();

        $run = $this->worked($this->failing());

        $this->assertSame(['failed', 'node'], [$run->status, $run->failure]);
        $this->assertSame($run->getKey(), FailureMail::query()->sole()->run_id);
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'The mail server is down.');
    }

    // Fails without: RunEnded raised before the mails are told
    public function test_the_event_has_been_raised_when_the_mail_is_sent(): void
    {
        $told = [];
        Event::listen([RunEnded::class, MessageSending::class], function (object $event) use (&$told) {
            $told[] = $event::class;
        });

        // Given up before it was played: no withEnding() puts this mail off.
        (new RunQueued($this->asked($this->failing())->getKey(), 270, time()))->failed(null);

        $this->assertSame([RunEnded::class, MessageSending::class], $told);
    }

    /** @return array<string, array{bool}> */
    public static function reporting(): array
    {
        return ['what it throws is let out' => [false], 'what it throws is reported' => [true]];
    }

    // Fails without: the mails told also where a listener throws
    #[DataProvider('reporting')]
    public function test_a_listener_that_throws_loses_no_mail(bool $reporting): void
    {
        config(['plexus.failures.to' => null]);
        $run = $this->worked($this->failing());
        config(['plexus.failures.to' => 'editor@example.com']);
        $heard = false;
        Event::listen(RunEnded::class, function () use (&$heard) {
            $heard = true;

            throw new \LogicException('A listener failed.');
        });

        try {
            $this->app->make(Ending::class)->raise($run, $reporting);
        } catch (\LogicException) {
        }

        $this->assertTrue($heard);
        $this->assertSame([self::KEPT], $this->sent());
    }

    // Fails without: one ending told twice taken as one failure
    public function test_a_run_that_a_listener_sends_on_at_once_is_mailed_once_for_its_last_failure(): void
    {
        $sent = false;
        Event::listen(RunEnded::class, function (RunEnded $event) use (&$sent) {
            if (! $sent) {
                $sent = true;
                $this->travel(5)->minutes();
                // As a worker does that is quicker than the first ending's mail.
                $this->work($this->sentOn($event->run));
            }
        });

        $this->worked($this->failing());

        $this->assertSame(['Run failed again: Kept, at the step send'], $this->sent());
        $this->assertNull(FailureMail::query()->sole()->held);
    }

    // Fails without: the sending counted as the run's, so that what a listener starts has the run as its origin
    public function test_the_run_is_the_origin_of_what_its_mail_starts(): void
    {
        $origin = null;
        Event::listen(MessageSending::class, function () use (&$origin) {
            $origin = $this->app->make(Playing::class)->origin()?->run;
        });

        $run = $this->worked($this->failing());

        $this->assertSame($run->getKey(), $origin);
    }

    // Fails without: the failures of the hour held for the sweep, and those that ended otherwise since left out
    public function test_the_hours_other_failures_go_out_in_one_mail_of_those_still_failed(): void
    {
        $fails = true;
        $version = $this->branching(['notify', 'hold', 'done'], later: self::failsWhile($fails));
        [$first, $stays, $goesWell, $isStopped] = array_map(fn () => $this->worked($version), range(1, 4));
        $fails = false;
        foreach ([$goesWell, $isStopped] as $run) {
            $this->travel(5)->minutes();
            $this->work($this->sentOn($run));
        }
        $this->takenOn($goesWell);
        $this->plexus()->stop($isStopped->fresh(), 'bob');
        $this->assertSame(['done', 'stopped'], [$goesWell->fresh()->status, $isStopped->fresh()->failure]);
        $this->assertSame(['Run failed: Branching, at the step notify'], $this->sent());

        $this->travel(51)->minutes();
        $swept = $this->sweep();

        $this->assertSame(['sent' => 1, 'fault' => null], $swept);
        $this->assertSame('1 more run of Branching failed', $this->sent()[1]);
        $this->assertStringContainsString("Since the mail about run {$first->getKey()}, ", $this->lastText());
        $this->assertSame([$stays->getKey()], $this->listed());
    }

    // Fails without: no mail where no held run is still failed
    public function test_an_hour_with_no_run_still_failed_sends_nothing(): void
    {
        $fails = true;
        $version = $this->flow(['send' => self::failsWhile($fails)]);
        $this->worked($version);
        $held = $this->worked($version);
        $fails = false;
        $this->work($this->sentOn($held));
        $this->travel(61)->minutes();

        $this->assertSame(['sent' => 0, 'fault' => null], $this->sweep());
        $this->assertCount(1, $this->sent());
    }

    // Fails without: the question whether the flow is still there once its held runs are read
    public function test_the_held_runs_of_a_flow_deleted_meanwhile_are_not_mailed(): void
    {
        $version = $this->failing();
        $this->worked($version);
        $this->worked($version);
        $this->travel(61)->minutes();
        DB::listen(function (QueryExecuted $query) use ($version) {
            if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'plexus_runs')) {
                $version->flow->delete();
            }
        });

        $this->assertSame(['sent' => 0, 'fault' => null], $this->sweep());
        $this->assertCount(1, $this->sent());
        Exceptions::assertNothingReported();
    }

    // Fails without: the held runs ordered by when they failed and not by their ids
    public function test_the_held_runs_are_listed_by_when_they_failed(): void
    {
        $version = $this->failing();
        [, $earlier, $later] = array_map(fn () => $this->worked($version), range(1, 3));
        $this->travel(5)->minutes();
        $this->work($this->sentOn($earlier));
        $this->travel(56)->minutes();

        $this->sweep();

        $this->assertSame([$later->getKey(), $earlier->getKey()], $this->listed());
    }

    // Fails without: each mail of the sweep in a try of its own, its fault reported and handed over
    public function test_a_mail_of_the_sweep_that_cannot_be_sent_keeps_no_other_from_going(): void
    {
        foreach (['kept', 'other'] as $slug) {
            $version = $this->failing($slug);
            $this->worked($version);
            $this->worked($version);
        }
        $this->travel(61)->minutes();
        $this->firstMailFails();

        ['sent' => $sent, 'fault' => $fault] = $this->sweep();

        $this->assertSame([1, 'The mail server is down.'], [$sent, $fault?->getMessage()]);
        $this->assertSame([$fault], Exceptions::reported());
    }

    // Fails without: each hour taken only once the mail of the one before it has gone
    public function test_the_sweep_leaves_the_later_hours_held_while_it_sends_a_mail(): void
    {
        foreach (['kept', 'other'] as $slug) {
            $version = $this->failing($slug);
            $this->worked($version);
            $this->worked($version);
        }
        $this->travel(61)->minutes();
        $held = [];
        Event::listen(MessageSending::class, function () use (&$held) {
            $held[] = FailureMail::query()->whereNotNull('held')->count();
        });

        $this->sweep();

        $this->assertSame([1, 0], $held);
    }

    // Fails without: the fault of an hour that could not be taken handed over by the sweep
    public function test_the_sweep_answers_the_fault_of_an_hour_it_cannot_take(): void
    {
        $version = $this->failing();
        $this->worked($version);
        $this->worked($version);
        $this->travel(61)->minutes();
        $broken = new \PDOException('Lock wait timeout exceeded');
        DB::connection()->beforeExecuting(
            fn (string $sql) => str_starts_with($sql, 'update') ? throw $broken : null,
        );

        $this->assertSame(['sent' => 0, 'fault' => $broken], $this->sweep());
    }

    // Fails without: what the hour held sent by the flow's next failure, before its own mail
    public function test_with_no_sweep_the_next_failure_sends_what_the_hour_held_first(): void
    {
        $version = $this->failing();
        $this->worked($version);
        $this->worked($version);
        $this->travel(61)->minutes();

        $this->worked($version);

        $this->assertSame([self::KEPT, '1 more run of Kept failed', self::KEPT], $this->sent());
    }

    // Fails without: the mail of what the hour held in a try of its own
    public function test_an_hours_mail_that_cannot_be_sent_does_not_keep_the_next_failures_own_from_going(): void
    {
        $version = $this->failing();
        $this->worked($version);
        $this->worked($version);
        $this->travel(61)->minutes();
        $this->firstMailFails();
        $sent = [];
        Event::listen(MessageSent::class, function (MessageSent $mail) use (&$sent) {
            $sent[] = $mail->message->getSubject();
        });

        $this->worked($version);

        $this->assertSame([self::KEPT], $sent);
        Exceptions::assertReportedCount(1);
    }

    // Fails without: an hour for each flow
    public function test_another_flows_failure_is_mailed_at_once(): void
    {
        $this->worked($this->failing());
        $this->worked($this->failing('other'));

        $this->assertSame([self::KEPT, 'Run failed: Other, at the step send'], $this->sent());
    }

    // Fails without: a run a schedule started still unwatched, and told of again, once a person has sent it on
    public function test_a_run_that_failed_again_is_held_inside_the_hour_and_mailed_as_again_after_it(): void
    {
        $run = $this->worked($this->failing());
        $this->travel(5)->minutes();
        $this->work($this->sentOn($run));
        $this->assertSame([[self::KEPT], [$run->getKey()]], [$this->sent(), FailureMail::query()->sole()->held]);

        $this->travel(56)->minutes();
        $this->work($this->sentOn($run->fresh()));

        $this->assertSame([self::KEPT, 'Run failed again: Kept, at the step send'], $this->sent());
    }

    // Fails without: one ending told twice taken as one failure
    public function test_an_ending_told_twice_is_mailed_once(): void
    {
        $run = $this->worked($this->failing());

        $this->app->make(MailFailures::class)->ended($run);

        $this->travel(61)->minutes();
        $this->assertSame(0, $this->sweep()['sent']);
        $this->assertSame([self::KEPT], $this->sent());
    }

    // Fails without: the endings no play wrote told too
    public function test_a_run_closed_as_expired_or_abandoned_is_mailed(): void
    {
        $expired = $this->asked($this->failing());
        $this->app->make(QueuedRuns::class)->play($expired->getKey(), time() - 200_000, 270);
        $this->assertSame(['Run failed: Kept'], $this->sent());

        $abandoned = $this->asked($this->failing('other'));
        // As its job leaves it where the worker dies.
        $abandoned->update(['status' => 'running']);
        $this->travel(1)->days();
        $this->artisan('plexus:prune')->assertExitCode(0);

        $this->assertSame(['expired', 'limit'], [$expired->fresh()->failure, $abandoned->fresh()->failure]);
        $this->assertSame(['Run failed: Kept', 'Run failed: Other'], $this->sent());
    }

    public static function startsOfAWait(): array
    {
        return [
            'a schedule' => [StartedBy::SCHEDULE, null, 'a schedule'],
            'the code, where it asked' => [null, null, "the application's code or the console"],
            'a press of a person' => [StartedBy::MANUAL, RunNow::caller('ada'), 'Run now on the dashboard, by ada'],
            'a press' => [StartedBy::MANUAL, RunNow::caller(null), 'Run now on the dashboard'],
        ];
    }

    // Fails without: a run that has waited taken as unwatched, whoever started it, and who pressed "Run now"
    #[DataProvider('startsOfAWait')]
    public function test_a_run_that_failed_after_its_answer_is_mailed(?string $by, ?string $caller, string $said): void
    {
        $run = $by === null ? $this->aWaitingRun() : $this->worked($this->waits(), $by, $caller);
        $this->refusesItsAnswer();

        $this->takenOn($run);

        $this->assertSame(['Run failed: Waits, at the step pause'], $this->sent());
        $this->assertStringContainsString("Started by: {$said}\n", $this->lastText());
    }

    // Fails without: a wait that ended by its time counted as a wait
    public function test_a_run_that_failed_as_its_waits_time_was_over_is_mailed(): void
    {
        $run = $this->aWaitingRun();
        $this->refusesItsAnswer();
        $this->travel(61)->minutes();
        $runs = $this->app->make(WaitingRuns::class);
        $runs->sweep();

        $runs->resume($this->waitOf($run)->getKey(), 270);

        $this->assertSame(['none', 'failed'], [$this->waitOf($run)->answer, $run->fresh()->status]);
        $this->assertSame(['Run failed: Waits, at the step pause'], $this->sent());
    }

    // Fails without: what the run's own row says asked before the table and the settings
    public function test_a_failed_chat_run_asks_the_database_nothing(): void
    {
        $run = $this->aChatTurn();
        $this->assertSame('failed', $run->status);
        $this->app->forgetScopedInstances();
        $asked = [];
        DB::listen(function ($query) use (&$asked) {
            $asked[] = $query->sql;
        });

        $this->app->make(MailFailures::class)->ended($run);

        $this->assertSame([[], []], [$asked, $this->sent()]);
    }
}
