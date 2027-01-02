<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Dashboard\Resources\EvaluationResource;
use NeuroMomentum\Plexus\Dashboard\Resources\RunResource;
use NeuroMomentum\Plexus\Dashboard\Resources\TriggerResource;
use NeuroMomentum\Plexus\Dashboard\Resources\WaitResource;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\ToolCall;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Nodes\TransformNode;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\HaltedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Tests\Support\ApprovalFlow;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\EndedRuns;
use NeuroMomentum\Plexus\Tests\Support\LoopingFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutChainMigration;
use NeuroMomentum\Plexus\Tests\Support\WithoutForeignKeys;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class RunsEndpointTest extends TestCase
{
    use ApprovalFlow;
    use EndedRuns;
    use LoopingFlow;
    use RefreshDatabase;
    use WithoutChainMigration;
    use WithoutForeignKeys;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
    }

    private function file(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
    }

    private function decide(): Version
    {
        return $this->app->make(Plexus::class)->import($this->file());
    }

    private function cases(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true);
    }

    private function fake(AgentResult ...$results): FakeCaller
    {
        $fake = new FakeCaller(...$results);
        $this->app->instance(Caller::class, $fake);

        return $fake;
    }

    private function answer(string $kind, string $text = ''): AgentResult
    {
        return new AgentResult('', ['kind' => $kind, 'lang' => 'en', 'text' => $text], [], 'stop', new Usage('anthropic', 'claude-haiku-5-5', 20, 90, 5890, 0));
    }

    /** @param array<string, mixed> $attributes */
    private function addRun(Version $version, array $attributes = []): Run
    {
        return Run::create($attributes + [
            'flow_id' => $version->flow_id,
            'version_id' => $version->getKey(),
            'triggered_by' => 'manual',
            'status' => 'done',
            'input' => ['text' => 'Hello'],
            'started_at' => '2026-11-28 08:00:00',
        ]);
    }

    public function test_the_cards_link_lists_as_many_runs_as_the_card_counts(): void
    {
        // Fails without: the bound `started_at >= ListParameters::edge($since, true)` in FlowResource::unattended(), the runs list's own bound for `from`.
        $zone = 'Europe/Vilnius';
        $before = date_default_timezone_get();
        config(['app.timezone' => $zone]);
        date_default_timezone_set($zone);

        try {
            $version = $this->decide();
            $this->travelTo(CarbonImmutable::parse('2026-12-07 23:30:00', 'UTC'));
            $at = fn (string $utc) => CarbonImmutable::parse($utc, 'UTC')->setTimezone($zone);
            $this->addRun($version, ['triggered_by' => 'schedule', 'status' => 'failed', 'failure' => 'provider', 'started_at' => $at('2026-12-01 00:00:00')]);
            $this->addRun($version, ['triggered_by' => 'schedule', 'status' => 'failed', 'failure' => 'provider', 'started_at' => $at('2026-11-30 23:59:59')]);
            $this->addRun($version, ['triggered_by' => 'webhook', 'status' => 'refused', 'failure' => 'budget', 'started_at' => $at('2026-12-05 10:00:00')]);
            $this->addRun($version, ['triggered_by' => 'schedule', 'status' => 'queued', 'started_at' => $at('2026-12-07 23:00:00')]);
            $this->addRun($version, ['triggered_by' => 'schedule', 'status' => 'queued', 'started_at' => $at('2026-12-07 23:25:00')]);
            $this->addRun($version, ['triggered_by' => 'manual', 'status' => 'failed', 'failure' => 'provider', 'started_at' => $at('2026-12-05 10:00:00')]);

            $flows = $this->getJson('/plexus/api/flows')->assertOk();
            $count = $flows->json('flows.0.unattended_unwell');
            $since = $flows->json('unattended_since');

            $this->assertSame(3, $count);
            $this->assertSame($count, $this->getJson("/plexus/api/runs?flow=decide&triggered_by=unattended&status=unwell&from={$since}")->assertOk()->json('total'));
        } finally {
            date_default_timezone_set($before);
        }
    }

    /** @return list<int> */
    private function ids(string $query): array
    {
        return array_column($this->getJson('/plexus/api/runs'.$query)->assertOk()->json('runs'), 'id');
    }

    public function test_a_waiting_run_and_a_stored_refusal_are_listed_and_read_as_any_run(): void
    {
        $version = $this->decide();
        $waiting = $this->addRun($version, ['status' => 'queued', 'queued_at' => '2026-11-28 08:00:00', 'request_key' => 'order-7', 'input' => ['text' => 'Report, please.']]);
        $refused = $this->addRun($version, [
            'status' => 'refused', 'failure' => 'budget', 'triggered_by' => 'schedule', 'caller' => 'schedule:monday',
            'output' => ['text' => 'Closed for today.'], 'queued_at' => '2026-11-28 08:00:00', 'finished_at' => '2026-11-28 08:00:00',
        ]);

        $list = $this->getJson('/plexus/api/runs')->assertOk()->json('runs');
        $this->assertSame(
            [['refused', 'budget', 'schedule', 'Closed for today.', false], ['queued', null, 'manual', null, false]],
            array_map(fn (array $run) => [$run['status'], $run['failure'], $run['triggered_by'], $run['answered'], $run['called_model']], $list),
        );

        $read = $this->getJson('/plexus/api/runs/'.$waiting->getKey())->assertOk()->json('run');
        $this->assertSame(['queued', null, null, null, null, []], [$read['status'], $read['finished_at'], $read['output'], $read['duration_ms'], $read['cost_usd'], $read['steps']]);
        $read = $this->getJson('/plexus/api/runs/'.$refused->getKey())->assertOk()->json('run');
        $this->assertSame(['refused', 'budget', ['text' => 'Closed for today.'], 'schedule:monday', []], [$read['status'], $read['failure'], $read['output'], $read['caller'], $read['steps']]);

        // Five minutes after it was asked for, the waiting run is still on the queue.
        $this->travelTo('2026-11-28 08:05:00');
        $this->assertSame([$waiting->getKey()], $this->ids('?status=queued'));
        $this->assertSame([$refused->getKey()], $this->ids('?status=refused'));
    }

    public function test_a_queued_run_past_its_minutes_reads_as_expired_whatever_its_row_says(): void
    {
        $version = $this->decide();
        $this->travelTo('2026-12-07 08:20:00');
        $waiting = $this->addRun($version, ['status' => 'queued', 'triggered_by' => 'schedule', 'caller' => 'schedule:monday-morning', 'queued_at' => '2026-12-07 08:10:00', 'started_at' => '2026-12-07 08:10:00']);
        $dead = $this->addRun($version, ['status' => 'queued', 'triggered_by' => 'schedule', 'caller' => 'schedule:monday-morning', 'queued_at' => '2026-12-07 08:05:00', 'started_at' => '2026-12-07 08:05:00']);
        $closed = $this->addRun($version, ['status' => 'failed', 'failure' => 'expired', 'error' => Run::expiredSentence(), 'queued_at' => '2026-12-07 07:00:00', 'started_at' => '2026-12-07 07:00:00', 'finished_at' => '2026-12-07 07:20:00']);
        $failed = $this->addRun($version, ['status' => 'failed', 'failure' => 'provider']);

        $list = collect($this->getJson('/plexus/api/runs')->assertOk()->json('runs'))->keyBy('id');
        $this->assertSame(
            [false, true, true, false],
            [$list[$waiting->getKey()]['expired'], $list[$dead->getKey()]['expired'], $list[$closed->getKey()]['expired'], $list[$failed->getKey()]['expired']],
        );
        $this->assertSame('queued', $list[$dead->getKey()]['status'], 'The status is the row\'s, as stored.');

        $read = $this->getJson('/plexus/api/runs/'.$dead->getKey())->assertOk()->json('run');
        $this->assertSame(
            [true, '2026-12-07T08:05:00+00:00', '2026-12-07T08:20:00+00:00', 'The run waited on the queue for more than 15 minutes and was not played.', null],
            [$read['expired'], $read['queued_at'], $read['expires_at'], $read['expired_error'], $read['error']],
        );
        $read = $this->getJson('/plexus/api/runs/'.$waiting->getKey())->assertOk()->json('run');
        $this->assertSame([false, '2026-12-07T08:25:00+00:00', null], [$read['expired'], $read['expires_at'], $read['expired_error']]);
        $read = $this->getJson('/plexus/api/runs/'.$closed->getKey())->assertOk()->json('run');
        $this->assertSame([true, null, null, Run::expiredSentence()], [$read['expired'], $read['expires_at'], $read['expired_error'], $read['error']]);
    }

    // Fails without: Run::clockFrom() behind what the list, the page and its chain say, and resumed_at in their selects
    public function test_a_run_that_just_went_on_reads_queued_and_says_until_when(): void
    {
        $version = $this->decide();
        $this->travelTo('2026-12-07 08:20:00');
        $first = $this->addRun($version);
        $sent = $this->addRun($version, ['status' => 'queued', 'queued_at' => '2026-12-07 07:00:00', 'started_at' => '2026-12-07 07:00:00', 'resumed_at' => '2026-12-07 08:20:00'] + Origin::of($first)->columns());

        $row = collect($this->getJson('/plexus/api/runs')->assertOk()->json('runs'))->keyBy('id')[$sent->getKey()];
        $this->assertSame(['queued', false], [$row['status'], $row['expired']]);

        $read = $this->getJson('/plexus/api/runs/'.$sent->getKey())->assertOk();
        $this->assertSame([false, '2026-12-07T08:35:00+00:00', null], [$read->json('run.expired'), $read->json('run.expires_at'), $read->json('run.expired_error')]);
        $chained = collect($read->json('chain.rows'))->keyBy('id')[$sent->getKey()];
        $this->assertSame(['queued', false], [$read->json('chain.unended'), $chained['expired']]);
        // As the last run of a trigger it is read from columns of its own.
        $this->assertFalse(TriggerResource::lastRun(TriggerResource::runsOf([$sent->getKey()])->first(), new \DateTimeZone('UTC'))['expired']);

        // Taken by its job: the time at work counts from then.
        $sent->forceFill(['status' => 'running'])->save();
        $this->travelTo('2026-12-07 08:21:00');
        $this->assertSame(60_000, $this->getJson('/plexus/api/runs/'.$sent->getKey())->assertOk()->json('run.running_ms'));
    }

    public function test_reads_expired_agrees_with_the_scope_to_the_second(): void
    {
        $version = $this->decide();
        $rows = [];
        foreach (['08:05:00', '08:04:59', '08:05:01', '08:19:59', '08:00:00'] as $at) {
            $rows[] = $this->addRun($version, ['status' => 'queued', 'started_at' => '2026-12-07 '.$at]);
        }

        foreach (['2026-12-07 08:20:00', '2026-12-07 08:20:00.5'] as $now) {
            $this->travelTo(CarbonImmutable::parse($now));
            $said = collect($rows)->filter(fn (Run $run) => RunResource::readsExpired($run->fresh()))->map->getKey()->sort()->values()->all();
            $held = Run::query()->expired()->pluck('id')->sort()->values()->all();
            $this->assertNotSame([], $held);
            $this->assertSame($held, $said, 'At '.$now);
        }
    }

    public function test_a_run_is_narrowed_to_each_of_the_six_statuses(): void
    {
        $version = $this->decide();
        $this->travelTo('2026-12-07 08:20:00');
        $waiting = $this->addRun($version, ['status' => 'queued', 'started_at' => '2026-12-07 08:10:00'])->getKey();
        $dead = $this->addRun($version, ['status' => 'queued', 'started_at' => '2026-12-07 08:05:00'])->getKey();
        $closed = $this->addRun($version, ['status' => 'failed', 'failure' => 'expired', 'error' => Run::expiredSentence(), 'started_at' => '2026-12-07 07:00:00'])->getKey();
        $failed = $this->addRun($version, ['status' => 'failed', 'failure' => 'provider'])->getKey();
        $refused = $this->addRun($version, ['status' => 'refused', 'failure' => 'budget'])->getKey();
        $done = $this->addRun($version)->getKey();
        $running = $this->addRun($version, ['status' => 'running'])->getKey();

        $this->assertSame([$waiting], $this->ids('?status=queued'));
        $this->assertSame([$closed, $dead], $this->ids('?status=expired'));
        $this->assertSame([$refused], $this->ids('?status=refused'));
        $this->assertSame([$failed, $closed], $this->ids('?status=failed'));
        $this->assertSame([$done], $this->ids('?status=done'));
        $this->assertSame([$running], $this->ids('?status=running'));
        $this->assertSame([$closed, $dead], $this->ids('?status=expired&flow=decide'));
    }

    // Fails without: `failed_steps` in the list's select and the answer, and the `done_failed_step` arm of the filter.
    public function test_a_done_run_says_how_many_steps_failed_and_can_be_filtered_by_it(): void
    {
        $version = $this->decide();
        $handled = $this->addRun($version, ['failed_steps' => 2])->getKey();
        $this->addRun($version);
        $failed = $this->addRun($version, ['status' => 'failed', 'failure' => 'provider', 'failed_steps' => 1])->getKey();

        $listed = $this->getJson('/plexus/api/runs?status=done_failed_step')->assertOk()->json('runs');
        $this->assertSame([$handled], array_column($listed, 'id'));
        $this->assertSame(2, $listed[0]['failed_steps']);
        $this->assertSame([$failed], $this->ids('?status=unwell'));
        $this->assertSame(1, $this->getJson('/plexus/api/runs/'.$failed)->assertOk()->json('run.failed_steps'));
    }

    /**
     * The `tried_again` of each step of a run of `decide` whose node may be tried twice again.
     *
     * @param  list<array{0: string, 1: ?string, 2: ?string}>  $rows  the node, the port it was left by and the failure
     * @param  list<int>  $wentOnAfter  the number of the last row before each time the run went on
     * @return list<?array{number: int, of: int}>
     */
    private function triedAgain(array $rows, array $wentOnAfter = []): array
    {
        $file = $this->file();
        foreach ($file['version']['graph']['nodes'] as $index => $node) {
            if ($node['id'] === 'decide') {
                $file['version']['graph']['nodes'][$index]['config']['try_again'] = 2;
            }
        }
        $run = $this->addRun($this->app->make(Plexus::class)->import($file));
        foreach ($rows as $index => [$node, $port, $failure]) {
            Step::create(['run_id' => $run->getKey(), 'sequence' => $index + 1, 'node_id' => $node, 'type' => 'agent', 'port' => $port, 'failure' => $failure, 'started_at' => '2026-11-28 08:00:00']);
        }
        foreach ($wentOnAfter as $last) {
            (new Halt)->forceFill([
                'run_id' => $run->getKey(), 'flow_id' => $run->flow_id, 'failure' => 'node', 'halted_at' => now(), 'place' => 'step',
                'from_step' => $last, 'after_step' => $last, 'went_on_at' => now(), 'taken_at' => now(),
            ])->save();
        }

        return array_column($this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->json('run.steps'), 'tried_again');
    }

    // Fails without: Run::errorSaid() in RunResource::detail(), which the page draws as it is.
    public function test_a_failed_run_with_no_error_says_that_none_was_recorded(): void
    {
        $error = fn (string $status, ?string $error) => $this->getJson('/plexus/api/runs/'.$this->addRun($this->decide(), ['status' => $status, 'error' => $error])->getKey())->assertOk()->json('run.error');

        $this->assertSame(['No error was recorded.', 'No error was recorded.', 'Broken.', null], [$error('failed', ''), $error('failed', null), $error('failed', 'Broken.'), $error('done', null)]);
    }

    // Fails without: `tried_again` in RunResource::detail().
    public function test_each_row_of_a_step_that_was_tried_again_names_the_try_that_followed(): void
    {
        $this->assertSame([['number' => 2, 'of' => 3], ['number' => 3, 'of' => 3], null], $this->triedAgain([
            ['decide', null, 'provider'],
            ['decide', null, 'provider'],
            ['decide', 'out', null],
        ]));
    }

    // Fails without: the count ending at a row of the node that passed or was left by `error`.
    public function test_a_step_come_to_again_in_a_loop_counts_its_tries_anew(): void
    {
        $second = ['number' => 2, 'of' => 3];

        $this->assertSame([$second, null, $second, null, null, null], $this->triedAgain([
            ['decide', null, 'provider'],
            ['decide', 'out', null],
            ['decide', null, 'provider'],
            ['decide', 'error', 'provider'],
            ['decide', null, 'provider'],
            ['route', 'out', null],
        ]));
    }

    public function test_unwell_lists_the_failed_the_refused_and_the_queued_past_their_minutes(): void
    {
        // Fails without: the `'unwell' => $query->unwell()` arm of RunsController::apply().
        $version = $this->decide();
        $this->travelTo('2026-12-07 08:20:00');
        $waiting = $this->addRun($version, ['status' => 'queued', 'started_at' => '2026-12-07 08:05:01'])->getKey();
        $atItsMinutes = $this->addRun($version, ['status' => 'queued', 'started_at' => '2026-12-07 08:05:00'])->getKey();
        $closed = $this->addRun($version, ['status' => 'failed', 'failure' => 'expired', 'error' => Run::expiredSentence(), 'started_at' => '2026-12-07 07:00:00'])->getKey();
        $failed = $this->addRun($version, ['status' => 'failed', 'failure' => 'provider'])->getKey();
        $refused = $this->addRun($version, ['status' => 'refused', 'failure' => 'budget'])->getKey();
        $this->addRun($version);
        $this->addRun($version, ['status' => 'running']);

        $this->assertSame([$refused, $failed, $closed, $atItsMinutes], $this->ids('?status=unwell'));
        $this->assertNotContains($waiting, $this->ids('?status=unwell'));
        // Every run `expired` finds is among them.
        $this->assertSame([], array_diff($this->ids('?status=expired'), $this->ids('?status=unwell')));
    }

    public function test_unwell_chained_after_a_flow_keeps_to_that_flow(): void
    {
        // A pin: Eloquent groups a scope's OR by itself, and Run::scopeUnwell() nests it too, so no other flow's run comes in with the flow given.
        $version = $this->decide();
        $file = $this->file();
        $file['flow']['slug'] = 'other';
        $other = $this->app->make(Plexus::class)->import($file);
        $mine = $this->addRun($version, ['status' => 'failed', 'failure' => 'provider'])->getKey();
        $this->addRun($other, ['status' => 'failed', 'failure' => 'provider']);
        $this->addRun($other, ['status' => 'refused', 'failure' => 'budget']);

        $this->assertSame([$mine], $this->ids('?flow=decide&status=unwell'));
    }

    public function test_unattended_lists_only_the_runs_a_schedule_or_a_webhook_asked_for(): void
    {
        // Fails without: the `unattended` arm of RunsController::apply() for triggered_by.
        $version = $this->decide();
        // The hook's run was asked for, and started, at 2026-11-28 08:00:00 (see hooked()); five minutes later it still waits in time, so it is not unwell.
        $this->travelTo('2026-11-28 08:05:00');
        $this->addRun($version, ['triggered_by' => 'manual']);
        $this->addRun($version, ['triggered_by' => 'chat']);
        $this->addRun($version, ['triggered_by' => 'evaluation']);
        $overlap = $this->overlap($version);
        $hooked = $this->hooked($version);

        $this->assertSame([$hooked->getKey(), $overlap->getKey()], $this->ids('?triggered_by=unattended'));
        $this->assertSame([$overlap->getKey()], $this->ids('?triggered_by=unattended&status=unwell'));
    }

    // Fails without: StartedBy::UNATTENDED and StartedBy::ALL holding `record` and `event`, which the filter reads.
    public function test_unattended_lists_a_records_and_an_events_runs_and_record_lists_the_records_alone(): void
    {
        $version = $this->decide();
        $this->addRun($version, ['triggered_by' => 'manual']);
        $record = $this->addRun($version, ['triggered_by' => 'record']);
        $event = $this->addRun($version, ['triggered_by' => 'event']);

        $this->assertSame([$event->getKey(), $record->getKey()], $this->ids('?triggered_by=unattended'));
        $this->assertSame([$record->getKey()], $this->ids('?triggered_by=record'));
        $this->assertSame([$event->getKey()], $this->ids('?triggered_by=event'));
    }

    // Fails without: StartedBy::FLOW in StartedBy::ALL and StartedBy::UNATTENDED, which the filter reads
    public function test_a_run_a_flows_end_asked_for_is_listed_by_its_word_and_as_unattended(): void
    {
        $version = $this->decide();
        $this->addRun($version, ['triggered_by' => 'manual']);
        $ended = $this->addRun($version, ['triggered_by' => 'flow']);

        $this->assertSame([$ended->getKey()], $this->ids('?triggered_by=flow'));
        $this->assertSame([$ended->getKey()], $this->ids('?triggered_by=unattended'));
    }

    // Fails without: StartedBy::SUBFLOW in StartedBy::ALL and StartedBy::UNATTENDED, which the filter reads
    public function test_a_run_a_flow_called_is_listed_by_its_word_and_as_unattended(): void
    {
        $version = $this->decide();
        $this->addRun($version, ['triggered_by' => 'manual']);
        $called = $this->addRun($version, ['triggered_by' => 'subflow']);

        $this->assertSame([$called->getKey()], $this->ids('?triggered_by=subflow'));
        $this->assertSame([$called->getKey()], $this->ids('?triggered_by=unattended'));
    }

    public function test_the_filter_and_the_detail_of_an_expired_run_close_nothing(): void
    {
        $version = $this->decide();
        $this->travelTo('2026-12-07 08:20:00');
        $dead = $this->addRun($version, ['status' => 'queued', 'started_at' => '2026-12-07 08:05:00', 'queued_at' => '2026-12-07 08:05:00']);
        Event::fake([RunEnded::class]);
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });

        $this->assertSame([$dead->getKey()], $this->ids(''));
        $this->assertSame([$dead->getKey()], $this->ids('?status=expired'));
        $this->getJson('/plexus/api/runs/'.$dead->getKey())->assertOk();

        $this->assertNotSame([], $statements);
        foreach ($statements as $sql) {
            $this->assertMatchesRegularExpression('/^select /i', $sql);
        }
        Event::assertNotDispatched(RunEnded::class);
        $this->assertSame('queued', $dead->fresh()->status);
    }

    private function overlap(Version $version): Run
    {
        return $this->addRun($version, [
            'status' => 'refused', 'failure' => 'overlap', 'triggered_by' => 'schedule', 'caller' => 'schedule:monday-morning',
            'request_key' => 'schedule:monday-morning:2026-12-07T08:00', 'output' => ['text' => ''],
            'queued_at' => '2026-12-07 08:00:00', 'finished_at' => '2026-12-07 08:00:00',
        ]);
    }

    public function test_a_run_refused_as_an_overlap_is_listed_and_read_as_any_run(): void
    {
        $overlap = $this->overlap($this->decide());

        $list = $this->getJson('/plexus/api/runs')->assertOk()->json('runs');
        $this->assertSame(
            [['refused', 'overlap', 'schedule', '', false]],
            array_map(fn (array $run) => [$run['status'], $run['failure'], $run['triggered_by'], $run['answered'], $run['called_model']], $list),
        );

        $read = $this->getJson('/plexus/api/runs/'.$overlap->getKey())->assertOk()->json('run');
        $this->assertSame(['schedule:monday-morning', ['text' => ''], []], [$read['caller'], $read['output'], $read['steps']]);
    }

    public function test_the_filter_finds_the_runs_a_schedule_asked_for_alone_among_the_other_kinds(): void
    {
        $version = $this->decide();
        $this->addRun($version, ['triggered_by' => 'manual']);
        $this->addRun($version, ['triggered_by' => 'chat']);
        $this->addRun($version, ['triggered_by' => 'evaluation']);
        $overlap = $this->overlap($version);

        $this->assertSame([$overlap->getKey()], $this->ids('?triggered_by=schedule'));
    }

    private function hooked(Version $version): Run
    {
        return $this->addRun($version, [
            'status' => 'queued', 'triggered_by' => 'webhook', 'caller' => 'hook:github', 'request_key' => 'hook:7:evt_1042',
            'input' => ['event' => 'order.paid', 'order' => ['id' => 1042]], 'queued_at' => '2026-11-28 08:00:00', 'started_at' => '2026-11-28 08:00:00',
        ]);
    }

    public function test_a_run_a_hook_asked_for_is_listed_and_read_as_any_run(): void
    {
        $hooked = $this->hooked($this->decide());

        $list = $this->getJson('/plexus/api/runs')->assertOk()->json('runs');
        $this->assertSame(
            [['queued', null, 'webhook', null, null, false]],
            array_map(fn (array $run) => [$run['status'], $run['failure'], $run['triggered_by'], $run['asked'], $run['answered'], $run['called_model']], $list),
        );

        $read = $this->getJson('/plexus/api/runs/'.$hooked->getKey())->assertOk()->json('run');
        $this->assertSame(['hook:github', ['event' => 'order.paid', 'order' => ['id' => 1042]], []], [$read['caller'], $read['input'], $read['steps']]);
    }

    public function test_the_filter_finds_the_runs_a_webhook_asked_for_alone_among_the_other_kinds(): void
    {
        $version = $this->decide();
        $this->addRun($version, ['triggered_by' => 'manual']);
        $this->addRun($version, ['triggered_by' => 'chat']);
        $this->addRun($version, ['triggered_by' => 'evaluation']);
        $this->overlap($version);
        $hooked = $this->hooked($version);

        $this->assertSame([$hooked->getKey()], $this->ids('?triggered_by=webhook'));
    }

    public function test_runs_come_newest_first_fifty_a_page(): void
    {
        $version = $this->decide();
        $made = [];
        for ($i = 0; $i < 120; $i++) {
            $made[] = $this->addRun($version)->getKey();
        }

        $first = $this->getJson('/plexus/api/runs')->assertOk();

        $this->assertSame(['runs', 'page', 'pages', 'total'], array_keys($first->json()));
        $this->assertCount(50, $first->json('runs'));
        $this->assertSame(1, $first->json('page'));
        $this->assertSame(3, $first->json('pages'));
        $this->assertSame(120, $first->json('total'));
        $this->assertSame(array_slice(array_reverse($made), 0, 50), array_column($first->json('runs'), 'id'));
        $this->assertCount(20, $this->getJson('/plexus/api/runs?page=3')->assertOk()->json('runs'));
        $nine = $this->getJson('/plexus/api/runs?page=9')->assertOk();
        $this->assertSame([], $nine->json('runs'));
        $this->assertSame(9, $nine->json('page'));
        $this->assertSame(3, $nine->json('pages'));
        $this->assertSame(1, $this->getJson('/plexus/api/runs?flow=nobody')->assertOk()->json('pages'));
    }

    public function test_runs_are_filtered_by_flow_version_status_trigger_and_dates(): void
    {
        $one = $this->decide();
        $file = $this->file();
        $file['version']['graph']['nodes'][3]['config']['text'] = 'No.';
        $two = $this->app->make(Plexus::class)->import($file);
        $file = $this->file();
        $file['flow']['slug'] = 'other';
        $otherVersion = $this->app->make(Plexus::class)->import($file);

        $a = $this->addRun($one, ['started_at' => '2026-11-20 23:59:59'])->getKey();
        $b = $this->addRun($two, ['status' => 'failed', 'triggered_by' => 'chat', 'started_at' => '2026-11-21 00:00:00'])->getKey();
        $c = $this->addRun($two, ['status' => 'running', 'triggered_by' => 'evaluation', 'started_at' => '2026-11-22 23:59:59'])->getKey();
        $d = $this->addRun($otherVersion, ['started_at' => '2026-11-23 00:00:00'])->getKey();

        $this->assertSame([$d, $c, $b, $a], $this->ids(''));
        $this->assertSame([$c, $b, $a], $this->ids('?flow=decide'));
        $this->assertSame([$d], $this->ids('?flow=other'));
        $this->assertSame([], $this->ids('?flow=nobody'));
        $this->assertSame([$c, $b], $this->ids('?version='.$two->getKey()));
        $this->assertSame([$b], $this->ids('?status=failed'));
        $this->assertSame([$c], $this->ids('?status=running'));
        $this->assertSame([$b], $this->ids('?triggered_by=chat'));
        $this->assertSame([$c], $this->ids('?triggered_by=evaluation'));
        $this->assertSame([$c, $b], $this->ids('?from=2026-11-21&to=2026-11-22'));
        $this->assertSame([$d, $c, $b], $this->ids('?from=2026-11-21'));
        $this->assertSame([$b, $a], $this->ids('?to=2026-11-21'));
        $this->assertSame([$c], $this->ids('?flow=decide&status=running&triggered_by=evaluation&from=2026-11-22&to=2026-11-22'));
        $this->assertSame(2, $this->getJson('/plexus/api/runs?from=2026-11-21&to=2026-11-22')->json('total'));
    }

    public function test_a_filter_value_that_is_not_allowed_is_a_422_with_a_sentence(): void
    {
        $this->decide();

        foreach ([
            '?status=paused' => 'status must be queued, running, waiting, done, done_failed_step, failed, refused, expired or unwell.',
            '?status[]=done' => 'status must be queued, running, waiting, done, done_failed_step, failed, refused, expired or unwell.',
            '?status[]=expired' => 'status must be queued, running, waiting, done, done_failed_step, failed, refused, expired or unwell.',
            '?status=Unwell' => 'status must be queued, running, waiting, done, done_failed_step, failed, refused, expired or unwell.',
            '?triggered_by=cron' => 'triggered_by must be manual, draft, chat, evaluation, schedule, webhook, record, event, flow, subflow, mail, mcp or unattended.',
            '?triggered_by=Unattended' => 'triggered_by must be manual, draft, chat, evaluation, schedule, webhook, record, event, flow, subflow, mail, mcp or unattended.',
            '?from=yesterday' => 'from must be a date as YYYY-MM-DD.',
            '?from=2026-02-30' => 'from must be a date as YYYY-MM-DD.',
            '?to=2026-13-01' => 'to must be a date as YYYY-MM-DD.',
            '?page=0' => 'page must be a whole number of 1 or more.',
            '?page=-1' => 'page must be a whole number of 1 or more.',
            '?page=1.5' => 'page must be a whole number of 1 or more.',
            '?page=two' => 'page must be a whole number of 1 or more.',
            '?version=x' => 'version must be a whole number.',
            '?evaluation=x' => 'evaluation must be a whole number.',
            '?evaluation=1.5' => 'evaluation must be a whole number.',
            '?evaluation=-1' => 'evaluation must be a whole number.',
            '?evaluation[]=1' => 'evaluation must be a whole number.',
            '?chain=x' => 'chain must be a whole number.',
            '?chain=1.5' => 'chain must be a whole number.',
            '?chain=00' => 'chain must be a whole number.',
            '?chain[]=1' => 'chain must be a whole number.',
            '?thread[]=a' => 'thread must be a thread id.',
            '?flow[]=a' => 'flow must be a slug.',
            '?status=done&page=0&from=x' => 'from must be a date as YYYY-MM-DD.',
        ] as $query => $message) {
            $this->getJson('/plexus/api/runs'.$query)->assertStatus(422)->assertExactJson(['message' => $message]);
        }
    }

    public function test_a_day_is_a_utc_day_whatever_the_applications_timezone(): void
    {
        $version = $this->decide();
        $zone = 'Europe/Vilnius';
        $before = date_default_timezone_get();
        // The application's date handling reads the PHP default zone; the config says the same to the controller.
        config(['app.timezone' => $zone]);
        date_default_timezone_set($zone);

        try {
            $ids = [];
            foreach (['2026-11-27 23:59:59', '2026-11-28 00:00:00', '2026-11-28 23:59:59', '2026-11-29 00:00:00'] as $utc) {
                // An instant, written as the wall time of the application's zone, as the engine writes now().
                $ids[] = $this->addRun($version, ['started_at' => CarbonImmutable::parse($utc, 'UTC')->setTimezone($zone)])->getKey();
            }

            $this->assertSame([$ids[2], $ids[1]], $this->ids('?from=2026-11-28&to=2026-11-28'));
            $this->assertSame([$ids[3], $ids[2], $ids[1]], $this->ids('?from=2026-11-28'));
            $this->assertSame([$ids[2], $ids[1], $ids[0]], $this->ids('?to=2026-11-28&from=2026-11-27'));
        } finally {
            date_default_timezone_set($before);
        }
    }

    public function test_the_list_does_not_ask_the_database_once_a_row(): void
    {
        $version = $this->decide();
        $connection = (new Run)->getConnection();
        $counts = [];
        // Asked of the schema once and remembered: not queries of the list.
        Run::countsFailedSteps();
        Wait::migrated();
        Halt::migrated();

        foreach ([1, 50] as $total) {
            while (Run::count() < $total) {
                $run = $this->addRun($version);
                Step::create(['run_id' => $run->getKey(), 'sequence' => 1, 'node_id' => 'decide', 'type' => 'agent', 'model' => 'm', 'started_at' => '2026-11-28 08:00:00']);
            }
            $connection->flushQueryLog();
            $connection->enableQueryLog();
            $this->getJson('/plexus/api/runs?flow=decide')->assertOk();
            $queries = array_column($connection->getQueryLog(), 'query');
            $counts[] = count($queries);

            // Whether a run called a model is asked in the query of the runs, not of each run's steps.
            $steps = array_values(array_filter($queries, fn (string $query) => str_contains($query, 'plexus_steps')));
            $this->assertCount(1, $steps);
            $this->assertStringContainsString('exists', $steps[0]);
        }

        // The total, the runs, their flows, their versions and their kept states.
        $this->assertSame([5, 5], $counts);
    }

    private function thread(Version $version, ?array $meta = null): Thread
    {
        return Thread::create(['flow_id' => $version->flow_id, 'meta' => $meta]);
    }

    public function test_a_run_answers_the_runs_of_its_thread_in_order(): void
    {
        $version = $this->decide();
        $thread = $this->thread($version);
        $first = $this->addRun($version, ['thread_id' => $thread->getKey(), 'output' => ['text' => 'a', 'ended_at' => 'answered'], 'started_at' => '2026-11-28 08:00:00']);
        $second = $this->addRun($version, ['thread_id' => $thread->getKey(), 'status' => 'failed', 'output' => ['text' => 'b'], 'started_at' => '2026-11-28 08:01:00']);
        $third = $this->addRun($version, ['thread_id' => $thread->getKey(), 'status' => 'running', 'output' => 'not an array', 'started_at' => '2026-11-28 08:02:00']);
        $this->addRun($version, ['thread_id' => $this->thread($version)->getKey()]);

        $read = $this->getJson('/plexus/api/runs/'.$second->getKey())->assertOk();

        $this->assertSame([
            'id' => $thread->getKey(),
            'key' => null,
            'runs' => [
                ['id' => $first->getKey(), 'status' => 'done', 'started_at' => '2026-11-28T08:00:00+00:00', 'ended_at' => 'answered'],
                ['id' => $second->getKey(), 'status' => 'failed', 'started_at' => '2026-11-28T08:01:00+00:00', 'ended_at' => null],
                ['id' => $third->getKey(), 'status' => 'running', 'started_at' => '2026-11-28T08:02:00+00:00', 'ended_at' => null],
            ],
        ], $read->json('run.thread'));
    }

    public function test_a_run_on_no_thread_answers_no_thread_and_a_gone_thread_still_names_its_runs(): void
    {
        $version = $this->decide();
        $alone = $this->addRun($version);
        $this->getJson('/plexus/api/runs/'.$alone->getKey())->assertOk()->assertJsonPath('run.thread', null);

        // A thread id that no row has: the foreign key forbids it, so it is not checked.
        $id = '11111111-1111-4111-8111-111111111111';
        $this->withoutForeignKeys(function () use (&$orphan, $version, $id) {
            $orphan = $this->addRun($version, ['thread_id' => $id]);
        });
        $read = $this->getJson('/plexus/api/runs/'.$orphan->getKey())->assertOk();
        $this->assertSame($id, $read->json('run.thread.id'));
        $this->assertSame([$orphan->getKey()], array_column($read->json('run.thread.runs'), 'id'));
    }

    public function test_the_detail_asks_the_database_the_same_whatever_the_threads_length(): void
    {
        $version = $this->decide();
        $connection = (new Run)->getConnection();
        $counts = [];
        // Whether the waits' and the listeners' tables are there is asked of the schema once and remembered, so it is asked before counting.
        Wait::migrated();
        Listener::migrated();
        Halt::migrated();
        ToolCall::migrated();

        foreach ([1, 30] as $length) {
            $thread = $this->thread($version);
            $run = null;
            for ($i = 0; $i < $length; $i++) {
                $run = $this->addRun($version, ['thread_id' => $thread->getKey()]);
            }
            $connection->flushQueryLog();
            $connection->enableQueryLog();
            $read = $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk();
            $counts[] = count($connection->getQueryLog());
            $this->assertCount($length, $read->json('run.thread.runs'));
        }

        // The run with its flow, version and steps; the calls of its tools; its waits; its kept states; the result naming it; the thread's meta;
        // the thread's runs; the sums of its chain, which say that it is in none.
        $this->assertSame([12, 12], $counts);
    }

    public function test_runs_are_filtered_by_thread_and_by_evaluation(): void
    {
        $version = $this->decide();
        $one = $this->thread($version, ['evaluation' => 7]);
        $two = $this->thread($version, ['evaluation' => 70]);
        $text = $this->thread($version, ['evaluation' => '7']);
        $none = $this->thread($version);
        $a = $this->addRun($version, ['thread_id' => $one->getKey()])->getKey();
        $b = $this->addRun($version, ['thread_id' => $one->getKey(), 'status' => 'failed'])->getKey();
        $c = $this->addRun($version, ['thread_id' => $two->getKey()])->getKey();
        $d = $this->addRun($version, ['thread_id' => $text->getKey()])->getKey();
        $e = $this->addRun($version, ['thread_id' => $none->getKey()])->getKey();
        $f = $this->addRun($version)->getKey();

        $this->assertSame([$b, $a], $this->ids('?thread='.$one->getKey()));
        $this->assertSame([$e], $this->ids('?thread='.$none->getKey()));
        $this->assertSame([], $this->ids('?thread=nobody'));
        $this->assertSame([$d, $b, $a], $this->ids('?evaluation=7'));
        $this->assertSame([$d, $b, $a], $this->ids('?evaluation=007'));
        $this->assertSame([$c], $this->ids('?evaluation=70'));
        $this->assertSame([], $this->ids('?evaluation=8'));
        $this->assertSame([], $this->ids('?evaluation=99999999999999999999'));
        $this->assertSame([], $this->ids('?evaluation=0'));
        $this->assertSame([$b], $this->ids('?evaluation=7&status=failed&flow=decide&thread='.$one->getKey()));
        $this->assertSame([], $this->ids('?evaluation=70&thread='.$one->getKey()));
        $this->assertSame(3, $this->getJson('/plexus/api/runs?evaluation=7')->json('total'));
        $this->assertSame([$f, $e, $d, $c, $b, $a], $this->ids(''));
    }

    // Fails without: each of the three filters by a number reading zero, leading zeros and a number past 18 digits its own way.
    public function test_a_number_in_a_filter_is_read_by_the_rule_of_its_filter(): void
    {
        $version = $this->decide();
        $zero = $this->addRun($version, ['thread_id' => $this->thread($version, ['evaluation' => 0])->getKey()])->getKey();
        $run = $this->addRun($version)->getKey();
        $id = $version->getKey();
        $none = ['999999999999999999', '9999999999999999999'];

        $this->assertSame([$run, $zero], $this->ids("?version=00{$id}"));
        foreach (['0', '000', ...$none] as $value) {
            $this->assertSame([], $this->ids("?version={$value}"), $value);
        }
        // A host's own thread may hold `evaluation: 0`: no number asks for it.
        foreach (['000', ...$none] as $value) {
            $this->assertSame([], $this->ids("?evaluation={$value}"), $value);
        }
        foreach ($none as $value) {
            $this->assertSame([], $this->ids("?chain={$value}"), $value);
        }
        foreach (['version' => ['-1', '1.5'], 'chain' => ['0', '000', '-1']] as $name => $values) {
            foreach ($values as $value) {
                $this->getJson("/plexus/api/runs?{$name}={$value}")->assertStatus(422)->assertExactJson(['message' => "{$name} must be a whole number."]);
            }
        }
    }

    // Fails without: `chain` among the names the list walks, and the run that began the chain beside those that hold its id
    public function test_the_list_can_be_narrowed_to_a_chain(): void
    {
        $version = $this->decide();
        $first = $this->addRun($version);
        $started = $this->addRun($version, ['status' => 'failed'] + Origin::of($first)->columns());
        $deeper = $this->addRun($version, Origin::of($started)->columns());
        $other = $this->addRun($version);
        $this->addRun($version, Origin::of($other)->columns());
        $chain = $first->getKey();

        $this->assertSame([$deeper->getKey(), $started->getKey(), $chain], $this->ids("?chain={$chain}"));
        $this->assertSame([$started->getKey()], $this->ids("?chain=00{$chain}&status=failed&flow=decide"));
        $this->assertSame([], $this->ids('?chain=99999999999999999999'));
    }

    // Fails without: Listener::migrated() asked before the filter names the column
    public function test_before_the_migration_a_chain_is_the_run_of_that_id_alone(): void
    {
        $version = $this->decide();
        $run = $this->addRun($version)->getKey();
        $this->addRun($version);

        $this->withoutChainMigration(function () use ($run) {
            $connection = (new Run)->getConnection();
            $connection->flushQueryLog();
            $connection->enableQueryLog();

            $this->assertSame([$run], $this->ids("?chain={$run}"));
            $this->assertSame([$run], $this->ids("?chain=00{$run}"));
            $this->assertSame([], $this->ids('?chain=9999999999999999999'));
            $this->getJson('/plexus/api/runs?chain=0')->assertStatus(422);
            // SQLite takes the quoted name of a column that is not there for a text, so the statements are read.
            $this->assertStringNotContainsString('chain_run_id', implode("\n", array_column($connection->getQueryLog(), 'query')));
        });
    }

    public function test_a_thread_filter_that_is_no_uuid_matches_no_run_on_any_driver(): void
    {
        $version = $this->decide();
        $this->addRun($version, ['thread_id' => $this->thread($version)->getKey()]);

        $response = $this->getJson('/plexus/api/runs?thread=nobody');

        $response->assertOk();
        $this->assertSame([], $response->json('runs'));
        $this->assertSame(0, $response->json('total'));
    }

    public function test_filtering_by_evaluation_asks_the_database_the_same_whatever_the_rows(): void
    {
        $version = $this->decide();
        $connection = (new Run)->getConnection();
        $counts = [];
        // Asked of the schema once and remembered: not queries of the list.
        Run::countsFailedSteps();
        Wait::migrated();
        Halt::migrated();

        foreach ([1, 40] as $total) {
            while (Run::count() < $total) {
                $this->addRun($version, ['thread_id' => $this->thread($version, ['evaluation' => 3])->getKey()]);
            }
            $url = '/plexus/api/runs?evaluation=3&thread='.Thread::first()->getKey();
            $connection->flushQueryLog();
            $connection->enableQueryLog();
            $this->getJson($url)->assertOk();
            $counts[] = count($connection->getQueryLog());
        }

        $this->assertSame([5, 5], $counts);
    }

    public function test_a_run_says_whether_it_called_a_model(): void
    {
        $version = $this->decide();
        $called = $this->addRun($version, ['cost_usd' => null]);
        Step::create(['run_id' => $called->getKey(), 'sequence' => 1, 'node_id' => 'start', 'type' => 'trigger.manual', 'started_at' => '2026-11-28 08:00:00']);
        Step::create(['run_id' => $called->getKey(), 'sequence' => 2, 'node_id' => 'decide', 'type' => 'agent', 'model' => 'unpriced-1', 'started_at' => '2026-11-28 08:00:00']);
        $none = $this->addRun($version);
        Step::create(['run_id' => $none->getKey(), 'sequence' => 1, 'node_id' => 'start', 'type' => 'trigger.manual', 'started_at' => '2026-11-28 08:00:00']);
        $empty = $this->addRun($version);

        $listed = collect($this->getJson('/plexus/api/runs')->assertOk()->json('runs'))->keyBy('id');

        foreach ([[$called, true], [$none, false], [$empty, false]] as [$run, $model]) {
            $this->assertSame($model, $listed[$run->getKey()]['called_model'], (string) $run->getKey());
            $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->assertJsonPath('run.called_model', $model);
        }
    }

    public function test_long_words_are_cut_and_a_run_without_text_has_none(): void
    {
        $version = $this->decide();
        $exact = str_repeat('é', 200);
        $a = $this->addRun($version, ['input' => ['text' => str_repeat('é', 201)], 'output' => ['text' => $exact, 'ended_at' => 'answered_en']]);
        $b = $this->addRun($version, ['input' => [], 'output' => null]);
        $c = $this->addRun($version, ['input' => ['text' => ['not', 'a string']], 'output' => ['text' => 5, 'ended_at' => ['x']]]);
        $d = $this->addRun($version);
        $d->getConnection()->table('plexus_runs')->where('id', $d->getKey())->update(['input' => 'null', 'output' => '"odd"']);

        $runs = collect($this->getJson('/plexus/api/runs')->assertOk()->json('runs'))->keyBy('id');

        $this->assertSame($exact.'…', $runs[$a->getKey()]['asked']);
        $this->assertSame($exact, $runs[$a->getKey()]['answered']);
        $this->assertSame('answered_en', $runs[$a->getKey()]['ended_at']);
        foreach ([$b, $c, $d] as $run) {
            $this->assertNull($runs[$run->getKey()]['asked']);
            $this->assertNull($runs[$run->getKey()]['answered']);
            $this->assertNull($runs[$run->getKey()]['ended_at']);
        }
        $this->getJson('/plexus/api/runs/'.$d->getKey())->assertOk()->assertJsonPath('run.fixed', null);
        $this->getJson('/plexus/api/runs/'.$c->getKey())->assertOk()->assertJsonPath('run.input.text', ['not', 'a string']);
    }

    public function test_a_run_is_read_with_its_steps_in_order(): void
    {
        config(['plexus.prices' => ['claude-haiku-5-5' => ['input' => 1, 'output' => 5, 'cache_read' => 0.1, 'cache_write' => 1.25]]]);
        $version = $this->decide();
        $this->fake($this->answer('answer', 'We build agent flows.'));
        $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'What do you build?'], null, 'chat', null, ['caller' => '10.0.0.1', 'tag' => 'site']);
        $this->assertSame('done', $run->status);
        $run = $run->fresh();
        $steps = $run->steps()->get();
        $modelStep = $steps->first(fn (Step $step) => $step->model !== null);

        $response = $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk();

        $this->assertSame(['run', 'can', 'chain'], array_keys($response->json()));
        $detail = $response->json('run');
        $this->assertSame([
            'id', 'status', 'failure', 'flow', 'version', 'triggered_by', 'started_at', 'duration_ms', 'cost_usd', 'asked', 'answered', 'ended_at',
            'called_model', 'expired', 'failed_steps', 'wait', 'go_on', 'went_on', 'finished_at', 'input', 'output', 'error', 'fixed', 'caller', 'tag', 'thread_id', 'thread', 'evaluation', 'steps',
            'loops',
            'queued_at', 'expires_at', 'expired_error', 'running_ms', 'abandoned', 'waits', 'late', 'awaited_by', 'halts',
        ], array_keys($detail));
        $this->assertSame(['slug' => 'decide', 'name' => Flow::where('slug', 'decide')->value('name')], $detail['flow']);
        $this->assertSame(['id' => $version->getKey(), 'number' => 1, 'hash' => $version->hash], $detail['version']);
        $this->assertSame('chat', $detail['triggered_by']);
        $this->assertSame('What do you build?', $detail['asked']);
        $this->assertSame('We build agent flows.', $detail['answered']);
        $this->assertSame($run->output['ended_at'], $detail['ended_at']);
        $this->assertSame($run->input, $detail['input']);
        $this->assertSame($run->output, $detail['output']);
        $this->assertSame('10.0.0.1', $detail['caller']);
        $this->assertSame('site', $detail['tag']);
        $this->assertNull($detail['error']);
        $this->assertNull($detail['evaluation']);
        $this->assertSame($run->cost_usd, $detail['cost_usd']);
        $this->assertIsString($detail['cost_usd']);
        $this->assertNotNull($detail['finished_at']);

        $this->assertSame($steps->pluck('sequence')->all(), array_column($detail['steps'], 'sequence'));
        $this->assertSame($steps->pluck('node_id')->all(), array_column($detail['steps'], 'node_id'));
        $keys = ['sequence', 'node_id', 'type', 'port', 'duration_ms', 'cost_usd', 'provider', 'model', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens', 'input', 'output', 'error', 'failure', 'loaded_skills', 'turns', 'kept_skills', 'running_ms', 'called', 'said', 'tried_again', 'undone', 'tools'];
        foreach ($detail['steps'] as $step) {
            $this->assertSame($keys, array_keys($step));
        }
        $step = collect($detail['steps'])->firstWhere('node_id', $modelStep->node_id);
        $this->assertSame('claude-haiku-5-5', $step['model']);
        $this->assertSame('anthropic', $step['provider']);
        $this->assertSame([20, 90, 5890, 0], [$step['input_tokens'], $step['output_tokens'], $step['cache_read_tokens'], $step['cache_write_tokens']]);
        $this->assertSame($modelStep->cost_usd, $step['cost_usd']);
        $this->assertSame($modelStep->input, $step['input']);
        $this->assertSame($modelStep->output, $step['output']);
        $this->assertSame($modelStep->port, $step['port']);
    }

    public function test_a_fixed_answer_says_so(): void
    {
        $version = $this->decide();
        $run = $this->addRun($version, ['output' => ['text' => 'No.', 'ended_at' => 'declined', 'fixed' => true]]);
        $other = $this->addRun($version, ['output' => ['text' => 'Yes.', 'fixed' => false]]);

        $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->assertJsonPath('run.fixed', true);
        $this->getJson('/plexus/api/runs/'.$other->getKey())->assertOk()->assertJsonPath('run.fixed', false);
    }

    public function test_only_true_is_fixed_as_the_engine_reads_it(): void
    {
        $version = $this->decide();

        foreach ([[null, false], ['yes', false], [1, false], ['', false], [[true], false]] as [$stored, $fixed]) {
            $run = $this->addRun($version, ['output' => ['text' => 'Hi.', 'fixed' => $stored]]);

            $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->assertJsonPath('run.fixed', $fixed);
        }

        $absent = $this->addRun($version, ['output' => ['text' => 'Hi.']]);
        $this->getJson('/plexus/api/runs/'.$absent->getKey())->assertOk()->assertJsonPath('run.fixed', null);
    }

    public function test_a_run_still_running_is_read_with_nulls(): void
    {
        $version = $this->decide();
        $run = $this->addRun($version, ['status' => 'running', 'input' => []]);
        Step::create(['run_id' => $run->getKey(), 'sequence' => 1, 'node_id' => 'start', 'type' => 'trigger.manual', 'started_at' => '2026-11-28 08:00:00']);
        $this->travelTo('2026-11-28 08:00:05');

        $detail = $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->json('run');

        $this->assertSame('running', $detail['status']);
        foreach (['failure', 'duration_ms', 'cost_usd', 'asked', 'answered', 'ended_at', 'finished_at', 'output', 'error', 'fixed', 'caller', 'tag', 'thread_id', 'evaluation'] as $key) {
            $this->assertNull($detail[$key], $key);
        }
        $this->assertSame([], $detail['input']);
        $this->assertSame(
            ['sequence' => 1, 'node_id' => 'start', 'type' => 'trigger.manual', 'port' => null, 'duration_ms' => null, 'cost_usd' => null, 'provider' => null, 'model' => null,
                'input_tokens' => 0, 'output_tokens' => 0, 'cache_read_tokens' => 0, 'cache_write_tokens' => 0, 'input' => null, 'output' => null, 'error' => null, 'failure' => null,
                'loaded_skills' => [], 'turns' => null, 'kept_skills' => [], 'running_ms' => 5000, 'called' => null, 'said' => false, 'tried_again' => null, 'undone' => false, 'tools' => null],
            $detail['steps'][0],
        );
    }

    public function test_a_run_being_played_says_how_long_it_and_its_step_at_work_have_run_by_the_servers_clock(): void
    {
        $version = $this->decide();
        $run = $this->addRun($version, ['status' => 'running', 'input' => []]);
        foreach ([['start', '08:00:00', '08:00:00'], ['read', '08:00:00', '08:00:02'], ['pick', '08:00:02', '08:00:29']] as $i => [$node, $from, $to]) {
            Step::create(['run_id' => $run->getKey(), 'sequence' => $i + 1, 'node_id' => $node, 'type' => 'agent', 'port' => 'out', 'started_at' => "2026-11-28 {$from}", 'finished_at' => "2026-11-28 {$to}", 'duration_ms' => 1]);
        }
        Step::create(['run_id' => $run->getKey(), 'sequence' => 4, 'node_id' => 'facts', 'type' => 'judge', 'started_at' => '2026-11-28 08:00:29']);
        $this->travelTo('2026-11-28 08:00:41');

        $detail = $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->json('run');

        $this->assertSame(41000, $detail['running_ms']);
        $this->assertSame([null, null, null, 12000], array_column($detail['steps'], 'running_ms'));
    }

    public function test_a_run_that_is_not_being_played_says_no_time_at_work_though_a_step_was_left_unfinished(): void
    {
        $version = $this->decide();

        foreach (['done', 'failed', 'refused', 'queued'] as $status) {
            $run = $this->addRun($version, ['status' => $status]);
            Step::create(['run_id' => $run->getKey(), 'sequence' => 1, 'node_id' => 'start', 'type' => 'trigger.manual', 'started_at' => '2026-11-28 08:00:00']);
            $this->travelTo('2026-11-28 08:00:41');

            $detail = $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->json('run');

            $this->assertNull($detail['running_ms'], $status);
            $this->assertNull($detail['steps'][0]['running_ms'], $status);
        }
    }

    public function test_a_run_running_longer_than_the_abandoned_minutes_reads_as_abandoned_and_says_no_time_at_work(): void
    {
        config(['plexus.abandoned_minutes' => 15]);
        $version = $this->decide();
        $run = $this->addRun($version, ['status' => 'running', 'started_at' => '2026-11-28 08:00:00']);
        Step::create(['run_id' => $run->getKey(), 'sequence' => 1, 'node_id' => 'start', 'type' => 'trigger.manual', 'started_at' => '2026-11-28 08:00:00']);

        $this->travelTo('2026-11-28 08:14:59');
        $detail = $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->json('run');
        $this->assertFalse($detail['abandoned']);
        $this->assertSame(899000, $detail['running_ms']);

        // The rule of Run::scopeInFlight(), to the second: a run started the abandoned minutes ago is not in flight.
        $this->travelTo('2026-11-28 08:15:00');
        $detail = $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->json('run');
        $this->assertTrue($detail['abandoned']);
        $this->assertNull($detail['running_ms']);
        $this->assertNull($detail['steps'][0]['running_ms']);
    }

    // Fails without: RunResource::abandoned casts (int) of 0 or '' to 0 minutes, and every running run reads as abandoned
    #[DataProvider('unusableMinutes')]
    public function test_a_running_run_does_not_read_as_abandoned_when_the_abandoned_minutes_are_unusable($value): void
    {
        config(['plexus.abandoned_minutes' => $value]);
        $version = $this->decide();
        $run = $this->addRun($version, ['status' => 'running', 'started_at' => '2026-11-28 08:00:00']);
        $this->travelTo('2026-11-28 08:05:00');

        $this->assertFalse($this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->json('run.abandoned'));
    }

    public static function unusableMinutes(): array
    {
        return [[0], ['']];
    }

    public function test_only_a_run_still_running_can_read_as_abandoned(): void
    {
        $version = $this->decide();
        $this->travelTo('2026-11-29 08:00:00');

        foreach (['done', 'failed', 'refused'] as $status) {
            $run = $this->addRun($version, ['status' => $status]);
            $this->assertFalse($this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->json('run.abandoned'), $status);
        }
    }

    public function test_a_clock_behind_the_rows_says_a_time_at_work_of_zero_rather_than_a_negative_one(): void
    {
        $version = $this->decide();
        $run = $this->addRun($version, ['status' => 'running', 'started_at' => '2026-11-28 08:00:10']);
        Step::create(['run_id' => $run->getKey(), 'sequence' => 1, 'node_id' => 'start', 'type' => 'trigger.manual', 'started_at' => '2026-11-28 08:00:10']);
        $this->travelTo('2026-11-28 08:00:00');

        $detail = $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->json('run');

        $this->assertSame(0, $detail['running_ms']);
        $this->assertSame(0, $detail['steps'][0]['running_ms']);
    }

    public function test_a_failed_run_carries_its_error_and_its_failed_step(): void
    {
        $version = $this->decide();
        $this->fake(new AgentResult('overloaded', null, [], 'error', new Usage('anthropic', 'm1', 3, 0)));
        $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'What do you build?']);
        $this->assertSame('failed', $run->status);

        $detail = $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->json('run');

        $this->assertSame('failed', $detail['status']);
        $this->assertNotNull($run->failure);
        $this->assertSame($run->failure, $detail['failure']);
        $this->assertStringContainsString('overloaded', $detail['error']);
        $failed = collect($detail['steps'])->first(fn (array $step) => $step['failure'] !== null);
        $this->assertNotNull($failed);
        $this->assertStringContainsString('overloaded', $failed['error']);
        $this->assertSame($run->failure, $this->getJson('/plexus/api/runs?status=failed')->json('runs.0.failure'));
    }

    public function test_a_run_played_by_an_evaluation_names_its_play(): void
    {
        $version = $this->decide();
        $this->app->make(Plexus::class)->cases('decide', $this->cases());
        $this->fake(
            $this->answer('decline'), $this->answer('decline'), $this->answer('decline'),
            $this->answer('answer', 'We build agent flows for Laravel.'), $this->answer('answer', 'A flow of 3 steps is quick.'),
        );
        $evaluation = $this->app->make(Evaluator::class)->play($version, 1);
        $result = $evaluation->results()->where('case_id', 'answering-1')->sole();
        $last = Run::findOrFail($result->plexus_run_id);
        $this->assertSame('evaluation', $last->triggered_by);
        // An earlier turn of the same play: on the evaluation's thread, but no result names it.
        $earlier = $this->addRun($version, ['thread_id' => $last->thread_id, 'triggered_by' => 'evaluation']);

        $this->assertSame(
            ['id' => $evaluation->getKey(), 'case_id' => 'answering-1', 'run_index' => $result->run_index, 'result_id' => $result->getKey()],
            $this->getJson('/plexus/api/runs/'.$last->getKey())->assertOk()->json('run.evaluation'),
        );
        $this->assertSame(
            ['id' => $evaluation->getKey(), 'case_id' => null, 'run_index' => null, 'result_id' => null],
            $this->getJson('/plexus/api/runs/'.$earlier->getKey())->assertOk()->json('run.evaluation'),
        );
        $this->assertSame(1, EvaluationResult::where('plexus_run_id', $last->getKey())->count());
    }

    public function test_reading_a_run_whose_thread_was_pruned_writes_nothing_and_is_still_200(): void
    {
        $version = $this->decide();
        $run = $this->addRun($version, ['thread_id' => null]);
        Step::create(['run_id' => $run->getKey(), 'sequence' => 1, 'node_id' => 'a', 'type' => 'agent', 'started_at' => '2026-11-28 08:00:00']);
        $before = [Run::count(), Step::count()];

        $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->assertJsonPath('run.thread_id', null)->assertJsonPath('run.evaluation', null);

        $this->assertSame($before, [Run::count(), Step::count()]);
    }

    public function test_an_unknown_run_is_a_json_404(): void
    {
        $this->decide();

        foreach (['999', 'abc', '1.5', '-1', '99999999999999999999999'] as $id) {
            $this->getJson('/plexus/api/runs/'.$id)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
    }

    public function test_runs_are_refused_to_one_who_may_not_view(): void
    {
        $run = $this->addRun($this->decide());
        Gate::define('viewPlexus', fn (?Authenticatable $user) => false);

        $this->getJson('/plexus/api/runs')->assertForbidden();
        $this->getJson('/plexus/api/runs/'.$run->getKey())->assertForbidden();
    }

    /** A step of a run, of this type, whose stored output is this. */
    private function stepWith(mixed $output, string $type = 'agent'): array
    {
        $run = $this->addRun($this->decide());
        Step::create(['run_id' => $run->getKey(), 'sequence' => 1, 'node_id' => 'decide', 'type' => $type, 'started_at' => '2026-11-28 08:00:00', 'output' => $output]);

        return $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->json('run.steps.0');
    }

    public function test_a_step_names_the_skills_it_loaded_from_its_successful_loads(): void
    {
        $loader = FlowAgent::loader();
        $load = fn (string $name, ?string $result = null, array $arguments = []) => [
            'name' => $loader, 'arguments' => ['name' => $name, ...$arguments], 'result' => $result ?? "Loaded the skill \"{$name}\".",
        ];

        $step = $this->stepWith(['text' => 'Done.', 'tool_calls' => [
            $load('draft-message'),
            ['name' => 'send_message', 'arguments' => ['name' => 'old-pricing'], 'result' => 'Loaded the skill "old-pricing".'],
            // The loader's own sentence for a name it does not know: nothing was loaded.
            $load('unknown', 'Skill [unknown] not found.'),
            // A result that names another skill than the call asked for is not this load.
            $load('services', 'Loaded the skill "draft-message".'),
            $load('old-pricing'),
            // Loaded twice, named once.
            $load('draft-message'),
        ]]);

        $this->assertSame(['draft-message', 'old-pricing'], $step['loaded_skills']);
    }

    // Fails without: the loads read of an agent's step alone, where another step gives on the calls an agent made
    public function test_a_step_that_gives_the_calls_of_an_agent_on_loaded_nothing(): void
    {
        $loaded = ['name' => FlowAgent::loader(), 'arguments' => ['name' => 'refunds'], 'result' => 'Loaded the skill "refunds".'];

        $this->assertSame([], $this->stepWith(['tool_calls' => [$loaded]], TransformNode::TYPE)['loaded_skills']);
    }

    public function test_a_step_whose_stored_output_is_odd_loaded_nothing_and_is_still_read(): void
    {
        $loader = FlowAgent::loader();
        foreach ([
            null,
            'text',
            ['tool_calls' => 'a call'],
            ['tool_calls' => ['a call', 5, null]],
            ['tool_calls' => ['first' => ['name' => $loader, 'arguments' => ['name' => 'a'], 'result' => 'Loaded the skill "a".']]],
            ['tool_calls' => [['name' => $loader, 'arguments' => 'a', 'result' => 'Loaded the skill "a".']]],
            ['tool_calls' => [['name' => $loader, 'arguments' => ['name' => ['a']], 'result' => 'Loaded the skill "a".']]],
            ['tool_calls' => [['name' => $loader, 'arguments' => ['name' => 'a'], 'result' => null]]],
            ['tool_calls' => [['name' => ['x'], 'arguments' => ['name' => 'a'], 'result' => 'Loaded the skill "a".']]],
        ] as $output) {
            $this->assertSame([], $this->stepWith($output)['loaded_skills'], json_encode($output));
        }
    }

    /** The decide flow with its agent allowed this many model turns. */
    private function decideAllowing(int $maxSteps): Version
    {
        $file = $this->file();
        foreach ($file['version']['graph']['nodes'] as $index => $node) {
            if ($node['id'] === 'decide') {
                $file['version']['graph']['nodes'][$index]['config']['max_steps'] = $maxSteps;
            }
        }

        return $this->app->make(Plexus::class)->import($file);
    }

    /** The first step of a run of this version, stored with these attributes. */
    private function stepOf(Version $version, array $attributes): array
    {
        $run = $this->addRun($version);
        Step::create($attributes + ['run_id' => $run->getKey(), 'sequence' => 1, 'node_id' => 'decide', 'type' => 'agent', 'started_at' => '2026-11-28 08:00:00']);

        return $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->json('run.steps.0');
    }

    public function test_a_step_names_the_skills_its_input_messages_kept_from_earlier_turns(): void
    {
        $version = $this->decide();
        $kept = fn (mixed $input) => $this->stepOf($version, ['input' => $input])['kept_skills'];

        $this->assertSame(['a', 'b', 'c'], $kept(['messages' => [
            ['role' => 'user', 'text' => 'Hi'],
            ['role' => 'assistant', 'text' => 'One', 'loaded' => ['a', 'b']],
            ['role' => 'user', 'text' => 'Again'],
            ['role' => 'assistant', 'text' => 'Two', 'loaded' => ['b', 'c']],
        ]]));
        $this->assertSame([], $kept(['messages' => [['role' => 'user', 'text' => 'Hi']]]));
    }

    public function test_only_an_agents_assistant_messages_count_as_skills_it_kept(): void
    {
        $version = $this->decide();
        $messages = ['messages' => [['role' => 'user', 'text' => 'Hi', 'loaded' => ['a']], ['role' => 'assistant', 'text' => 'One', 'loaded' => ['b']]]];

        $this->assertSame([], $this->stepOf($version, ['type' => 'classify', 'input' => $messages])['kept_skills']);
        $this->assertSame(['b'], $this->stepOf($version, ['input' => $messages])['kept_skills']);
        $this->assertSame([], $this->stepOf($version, ['input' => ['messages' => [['role' => 'user', 'text' => 'Hi', 'loaded' => ['a']]]]])['kept_skills']);
    }

    public function test_a_step_whose_stored_input_is_odd_kept_nothing_and_is_still_read(): void
    {
        $version = $this->decide();
        $kept = fn (mixed $input) => $this->stepOf($version, ['input' => $input])['kept_skills'];

        $this->assertSame([], $kept(null));
        $this->assertSame([], $kept('text'));
        $this->assertSame([], $kept(['text' => 'no messages']));
        $this->assertSame([], $kept(['messages' => 'text']));
        $this->assertSame([], $kept(['messages' => ['text', 4, null]]));
        $this->assertSame([], $kept(['messages' => [['role' => 'assistant', 'loaded' => 'a']]]));
        $this->assertSame(['b'], $kept(['messages' => [['role' => 'assistant', 'loaded' => [7, 'b', ['c'], null]]]]));
    }

    public function test_a_step_says_the_turns_its_agent_took_of_those_its_node_is_allowed(): void
    {
        $version = $this->decideAllowing(3);

        $this->assertSame(
            ['taken' => 2, 'allowed' => 3, 'at_limit' => false],
            $this->stepOf($version, ['output' => ['text' => 'Done.', 'finish' => 'stop', 'turns' => 2]])['turns'],
        );
        // The last turn it was allowed, and an answer on it: nothing was left undone.
        $this->assertSame(
            ['taken' => 3, 'allowed' => 3, 'at_limit' => false],
            $this->stepOf($version, ['output' => ['text' => 'Done.', 'finish' => 'stop', 'turns' => 3]])['turns'],
        );
        // The last turn it was allowed, spent on a call of a tool: no turn was left to run it.
        $this->assertSame(
            ['taken' => 3, 'allowed' => 3, 'at_limit' => true],
            $this->stepOf($version, ['output' => ['text' => '', 'finish' => 'tool_calls', 'turns' => 3]])['turns'],
        );
        // A stop keeps its turns too.
        $this->assertSame(
            ['taken' => 2, 'allowed' => 3, 'at_limit' => false],
            $this->stepOf($version, ['port' => 'cut', 'output' => ['text' => '', 'finish' => 'length', 'turns' => 2]])['turns'],
        );
    }

    public function test_an_agent_allowed_one_turn_is_never_at_its_limit(): void
    {
        // With one turn a called tool is reported to the flow, which is how such a node is meant to work.
        $this->assertSame(
            ['taken' => 1, 'allowed' => 1, 'at_limit' => false],
            $this->stepOf($this->decide(), ['output' => ['text' => '', 'finish' => 'tool_calls', 'turns' => 1]])['turns'],
        );
    }

    public function test_a_step_that_recorded_no_turns_says_none(): void
    {
        $version = $this->decideAllowing(3);

        // A step stored before turns were recorded, or made by a caller that does not count them.
        $this->assertNull($this->stepOf($version, ['output' => ['text' => 'Done.', 'finish' => 'stop']])['turns']);
        // What is stored is not trusted: a count that is no whole number of at least one is not a count.
        foreach ([null, 'text', ['turns' => null], ['turns' => '2'], ['turns' => 0], ['turns' => -1], ['turns' => 2.5], ['turns' => true], ['turns' => [2]]] as $output) {
            $this->assertNull($this->stepOf($version, ['output' => $output])['turns'], json_encode($output));
        }
        // Another type's step may keep a key of that name for something of its own.
        $this->assertNull($this->stepOf($version, ['type' => 'tool', 'output' => ['turns' => 2]])['turns']);
    }

    public function test_the_turns_allowed_are_not_known_of_a_step_whose_node_the_version_does_not_hold_as_an_agent(): void
    {
        $version = $this->decideAllowing(3);

        $this->assertSame(
            ['taken' => 2, 'allowed' => null, 'at_limit' => false],
            $this->stepOf($version, ['node_id' => 'gone', 'output' => ['finish' => 'tool_calls', 'turns' => 2]])['turns'],
        );
        // The version's node of that id is a condition: the step's type is not the graph's.
        $this->assertSame(
            ['taken' => 2, 'allowed' => null, 'at_limit' => false],
            $this->stepOf($version, ['node_id' => 'route', 'output' => ['finish' => 'stop', 'turns' => 2]])['turns'],
        );
    }

    /** A run of `news` waiting at its review, its draft given by the fake. */
    private function waitingNews(string ...$drafts): Run
    {
        $this->fake(...array_map(fn (string $draft) => $this->drafted($draft), $drafts ?: ['Draft one.']));
        $run = $this->app->make(Plexus::class)->run('news', ['text' => 'Hi']);
        $this->assertSame('waiting', $run->status);

        return $run;
    }

    // Fails without: RunResource::detail()'s waits, each WaitResource::row(), and the show's can.approve.
    public function test_a_waiting_run_reads_with_its_waits_and_the_ability_to_answer(): void
    {
        $this->freezeSecond();
        $this->app['env'] = 'local';
        $this->news();
        $run = $this->waitingNews('Draft one.', 'Draft two.');
        $first = $this->waitOf($run);
        $this->answeredByHand($first, 'no', 'Shorter.');
        $this->assertFalse($this->app->make(Interpreter::class)->resume($this->claimedByHand($first), $first));
        $review = Step::where('run_id', $run->getKey())->where('node_id', 'review')->orderBy('sequence')->firstOrFail();

        $response = $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk();

        $this->assertTrue($response->json('can.approve'));
        $waits = $response->json('run.waits');
        $this->assertCount(2, $waits);
        $now = now()->utc()->toIso8601String();
        $this->assertSame(
            ['no', 'Shorter.', 'ada', $now, $now, 1, $review->sequence, EvaluationResource::date($review->started_at)],
            [$waits[0]['answer'], $waits[0]['note'], $waits[0]['answered_by'], $waits[0]['answered_at'], $waits[0]['resumed_at'], $waits[0]['round'], $waits[0]['step'], $waits[0]['waiting_since']],
        );
        $this->assertSame([null, null, null, 2, 'Draft two.'], [$waits[1]['answer'], $waits[1]['answered_at'], $waits[1]['resumed_at'], $waits[1]['round'], $waits[1]['shown']]);
        $this->assertSame(['Publish this?', 3], [$waits[1]['question'], $waits[1]['rounds']]);
        foreach ($waits as $wait) {
            $this->assertArrayNotHasKey('context', $wait);
        }
        $this->assertNull($response->json('run.late'));
    }

    // Fails without: the list's line under the word, read without a query a row.
    public function test_the_list_says_what_a_waiting_run_waits_for(): void
    {
        $this->freezeSecond();
        $this->news();
        $news = $this->waitingNews();
        $this->later();
        $later = $this->app->make(Plexus::class)->run('later', ['text' => 'Hi']);
        $done = $this->addRun($this->version);

        $listed = fn () => collect($this->getJson('/plexus/api/runs')->assertOk()->json('runs'))->keyBy('id');
        $runs = $listed();

        $this->assertSame(['kind' => 'person', 'round' => 1, 'rounds' => 3, 'due_at' => now()->addDays(3)->utc()->toIso8601String(), 'late_minutes' => null, 'run' => null], $runs[$news->getKey()]['wait']);
        $this->assertSame(['kind' => 'time', 'round' => 1, 'rounds' => null, 'due_at' => now()->addHours(2)->utc()->toIso8601String(), 'late_minutes' => null, 'run' => null], $runs[$later->getKey()]['wait']);
        $this->assertNull($runs[$done->getKey()]['wait']);

        $this->waitOf($news)->update(['due_at' => now()->subMinutes(7)]);
        $this->assertSame(7, $listed()[$news->getKey()]['wait']['late_minutes']);

        $connection = (new Run)->getConnection();
        $counted = function (string $path) use ($connection): int {
            $connection->flushQueryLog();
            $connection->enableQueryLog();
            $this->getJson($path)->assertOk();

            return count($connection->getQueryLog());
        };
        $one = $counted('/plexus/api/runs?flow=later');
        $this->later(['for' => '3 hours']);
        $this->app->make(Plexus::class)->run('later', ['text' => 'Hi']);
        $this->app->make(Plexus::class)->run('later', ['text' => 'Hi']);
        $this->assertSame(3, Run::where('status', 'waiting')->whereIn('flow_id', [$this->flow->getKey()])->count());
        $this->assertSame($one, $counted('/plexus/api/runs?flow=later'));
        $this->assertSame(1, count(array_filter(array_column($connection->getQueryLog(), 'query'), fn (string $query) => str_contains($query, 'plexus_waits'))));
    }

    // Fails without: the graphs and the waits read for the waiting runs alone.
    public function test_a_page_with_no_waiting_run_reads_no_graph_and_no_wait(): void
    {
        $this->addRun($this->decide());
        $connection = (new Run)->getConnection();
        // Asked of the schema once and remembered: not a read of the waits.
        Wait::migrated();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $this->getJson('/plexus/api/runs')->assertOk()->assertJsonPath('total', 1);

        $queries = array_column($connection->getQueryLog(), 'query');
        $this->assertNotSame([], preg_grep('/plexus_runs/', $queries));
        $this->assertSame([], array_values(preg_grep('/\bgraph\b|plexus_waits/', $queries)));
    }

    // Fails without: the design's line naming plexus:schedule and the worker, read from the rows alone.
    public function test_a_run_whose_wait_ended_minutes_ago_and_did_not_go_on_says_so(): void
    {
        $this->freezeSecond();
        $this->news();
        $run = $this->waitingNews();
        $wait = $this->waitOf($run);
        $late = fn () => $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->json('run.late');

        $wait->update(['due_at' => now()->subMinutes(4)->subSeconds(59)]);
        $this->assertNull($late());
        $wait->update(['due_at' => now()->subMinutes(5)]);
        $this->assertSame(WaitResource::late(5), $late());

        $wait->update(['due_at' => now()->addDay(), 'answer' => 'yes', 'answered_by' => 'ada', 'answered_at' => now()->subMinutes(7)]);
        $this->assertSame(WaitResource::late(7), $late());

        $run->update(['status' => 'done']);
        $this->assertNull($late());
    }

    // Fails without: StartedBy::MAIL in StartedBy::ALL and StartedBy::UNATTENDED, which the filter reads
    public function test_the_runs_list_filters_by_mail(): void
    {
        $version = $this->decide();
        $this->addRun($version, ['triggered_by' => 'manual']);
        $mailed = $this->addRun($version, ['triggered_by' => 'mail']);

        $this->assertSame([$mailed->getKey()], $this->ids('?triggered_by=mail'));
        $this->assertSame([$mailed->getKey()], $this->ids('?triggered_by=unattended'));
    }

    // Fails without: StartedBy::MCP in StartedBy::ALL and StartedBy::UNATTENDED, which the filter reads
    public function test_the_runs_list_filters_by_mcp(): void
    {
        $version = $this->decide();
        $this->addRun($version, ['triggered_by' => 'manual']);
        $asked = $this->addRun($version, ['triggered_by' => 'mcp']);

        $this->assertSame([$asked->getKey()], $this->ids('?triggered_by=mcp'));
        $this->assertSame([$asked->getKey()], $this->ids('?triggered_by=unattended'));
    }

    /** Gives the reader these of the two abilities that send a run on, on a queue that plays outside the request. */
    private function maySendOn(string ...$abilities): void
    {
        config(['plexus.queue.connection' => 'database']);
        foreach (['runPlexus', 'approvePlexus'] as $ability) {
            Gate::define($ability, fn (?Authenticatable $user) => in_array($ability, $abilities, true));
        }
    }

    /** @return array<string, mixed> the run's row of the list */
    private function listed(Run $run): array
    {
        return collect($this->getJson('/plexus/api/runs')->assertOk()->json('runs'))->keyBy('id')[$run->getKey()];
    }

    /** @return array<string, mixed> the run as its page reads it */
    private function read(Run $run): array
    {
        return $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->json('run');
    }

    /** A step's work that fails the first $times it is done. */
    private static function failsFirst(int $times = 1): \Closure
    {
        $done = 0;

        return function () use (&$done, $times) {
            if ($done++ < $times) {
                throw new \RuntimeException('no');
            }

            return new Outcome('out', ['text' => 'sent']);
        };
    }

    // Fails without: go_on of the list and of the page, from the run's verdict.
    public function test_a_failed_run_says_whether_it_can_go_on(): void
    {
        $this->maySendOn('runPlexus');
        $limited = $this->atTheLimitOfSteps(3);
        $able = $this->aStepFailsAtThe(2);

        $offer = ['can' => true, 'stopped' => false, 'place' => 'step', 'failed_step' => true, 'reason' => null];
        $this->assertEquals($offer, $this->listed($able)['go_on']);
        $this->assertFalse($this->listed($able)['went_on']);
        $this->assertEquals($offer + ['sentence' => null, 'step' => 'send', 'not_again' => [], 'next' => null], $this->read($able)['go_on']);
        $this->assertSame([], $this->read($able)['halts']);
        $this->assertTrue($this->getJson('/plexus/api/runs/'.$able->getKey())->json('can.goOn'));

        $this->assertEquals(['can' => false, 'stopped' => false, 'place' => 'step', 'failed_step' => false, 'reason' => 'limit'], $this->listed($limited)['go_on']);
        $this->assertSame('This run reached the limit of 3 steps. Raise the limit in Settings and it can go on.', $this->read($limited)['go_on']['sentence']);
    }

    // Fails without: the queue's and the host's sentence in the list's row, the host's reason asked ahead of the queue.
    public function test_a_row_the_queue_or_the_host_stands_in_the_way_of_says_why(): void
    {
        $this->maySendOn('runPlexus');
        $run = $this->aStepFails();

        config(['plexus.queue.connection' => 'sync']);
        $said = $this->listed($run)['go_on'];
        $this->assertSame(['queue', "Nothing can be run from here: this host's queue would play the run inside the request."], [$said['reason'], $said['sentence']]);

        $this->app->make(Plexus::class)->unableToQueue(fn () => 'No worker runs here.');
        $said = $this->listed($run)['go_on'];
        $this->assertSame([false, 'host', 'No worker runs here.'], [$said['can'], $said['reason'], $said['sentence']]);
        $this->assertSame('No worker runs here.', $this->read($run)['go_on']['sentence']);
    }

    // Fails without: go_on null for one whom the ability the run takes does not allow.
    public function test_a_person_without_the_ability_is_offered_nothing(): void
    {
        $this->maySendOn('runPlexus');
        $failed = $this->aStepFails();
        $stopped = $this->stopped();

        foreach (['runPlexus' => [$failed, $stopped], 'approvePlexus' => [$stopped, $failed]] as $ability => [$offered, $not]) {
            $this->maySendOn($ability);

            $this->assertNotNull($this->listed($offered)['go_on'], $ability);
            $this->assertNotNull($this->read($offered)['go_on'], $ability);
            $this->assertNull($this->listed($not)['go_on'], $ability);
            $this->assertNull($this->read($not)['go_on'], $ability);
        }
    }

    // Fails without: the goings on in `halts`, and `went_on` once the run has ended since.
    public function test_a_run_that_went_on_says_when(): void
    {
        $this->maySendOn('runPlexus');
        $this->travelTo('2026-12-13 12:31:00');
        $run = $this->play($this->flow(['send' => self::failsFirst()]));
        $this->travelTo('2026-12-13 14:05:00');
        $job = $this->sentOn($run);
        $halt = ['failure' => 'node', 'halted_at' => '2026-12-13T12:31:00+00:00', 'went_on_at' => '2026-12-13T14:05:00+00:00', 'after_step' => 2];

        $this->assertSame([$halt], $this->read($run)['halts']);
        $this->assertSame([false, false], [$this->read($run)['went_on'], $this->listed($run)['went_on']]);

        $this->work($job);

        $this->assertSame([$halt], $this->read($run)['halts']);
        $this->assertSame([true, true], [$this->read($run)['went_on'], $this->listed($run)['went_on']]);
    }

    // Fails without: a going on that was refused before it was taken left out of `halts`.
    public function test_a_going_on_refused_before_it_was_taken_is_none(): void
    {
        $this->maySendOn('runPlexus');
        $run = $this->refusedAsItWentOn();

        $this->assertSame(['failed', []], [$this->read($run)['status'], $this->read($run)['halts']]);
        $this->assertFalse($this->listed($run)['went_on']);
    }

    // Fails without: `next`, from the wait the stop ended, and `own` told by the step's type.
    public function test_a_stopped_wait_says_what_it_waits_for_and_whose_type_it_is(): void
    {
        $this->maySendOn('approvePlexus');
        $own = $this->stopped();
        $this->travelTo('2026-12-15 09:00:00');
        $this->later();
        $delayed = $this->plexus()->stop($this->plexus()->run('later', []), 'bob');
        $this->asks();
        $this->thanks();
        $caller = $this->plexus()->stop($this->thank(), 'bob');
        $called = $this->calledBy($caller);
        $approval = $this->plexus()->stop($this->plexus()->run('customer-note', []), 'bob');

        $person = ['kind' => 'person', 'due_at' => null, 'passed' => false, 'run' => null, 'goes_on' => false];
        $this->assertSame($person + ['own' => true], $this->read($own)['go_on']['next']);
        $this->assertSame($person + ['own' => false], $this->read($approval)['go_on']['next']);
        $this->assertSame(
            ['kind' => 'time', 'due_at' => '2026-12-15T11:00:00+00:00', 'passed' => false, 'run' => null, 'goes_on' => false, 'own' => false],
            $this->read($delayed)['go_on']['next'],
        );
        $next = ['kind' => 'run', 'due_at' => null, 'passed' => false, 'run' => $called->getKey(), 'goes_on' => true, 'own' => false];
        $this->assertSame($next, $this->read($caller)['go_on']['next']);

        $this->travelTo('2026-12-15 12:00:00');
        $this->assertTrue($this->read($delayed)['go_on']['next']['passed']);
        // Stopped with its caller it goes on with it; so does one that waits or plays; one that has ended does not.
        foreach (['queued' => true, 'running' => true, 'waiting' => true, 'done' => false, 'failed' => false] as $status => $goesOn) {
            Run::query()->whereKey($called->getKey())->update(['status' => $status, 'failure' => $status === 'failed' ? 'node' : null]);

            $this->assertSame($goesOn, $this->read($caller)['go_on']['next']['goes_on'], $status);
        }
    }

    // Fails without: `undone` from the step gone on from to the last one played before that ending, and on no other.
    public function test_a_failure_the_run_went_on_from_is_undone_and_an_earlier_one_is_not(): void
    {
        $this->maySendOn('runPlexus');
        $later = $this->aLaterStepFailed();
        $this->sentOn($later);

        $this->assertSame([false, false, true], array_column($this->read($later)['steps'], 'undone'));
    }

    // Fails without: the rows of every going on marked, and each going on listed.
    public function test_each_of_two_goings_on_undoes_its_own_failure(): void
    {
        $this->maySendOn('runPlexus');
        $run = $this->play($this->flow(['send' => self::failsFirst(2)]));
        $this->work($this->sentOn($run));
        $this->work($this->sentOn($run->refresh()));

        $this->assertSame([false, true, true, false], array_column($this->read($run)['steps'], 'undone'));
        $this->assertSame([2, 3], array_column($this->read($run)['halts'], 'after_step'));
    }

    // Fails without: `failed_step` for a run that failed after its step took the answer.
    public function test_a_run_that_failed_after_an_answer_failed_at_a_step(): void
    {
        $this->maySendOn('runPlexus');
        $run = $this->failsAfterItsAnswer();

        $said = $this->read($run)['go_on'];

        $this->assertSame(['answer', true, 'pause'], [$said['place'], $said['failed_step'], $said['step']]);
    }

    // Fails without: the tries counted anew where a going on stands between two rows of one step.
    public function test_a_step_before_a_going_on_is_not_tried_again_by_the_row_after_it(): void
    {
        $rows = [['start', 'out', null], ['decide', null, 'node'], ['decide', null, 'node'], ['decide', 'judged', null]];

        $this->assertSame([null, null, ['number' => 2, 'of' => 3], null], $this->triedAgain($rows, wentOnAfter: [2]));
    }

    // Fails without: the tries counted anew at each going on, not at the last one alone.
    public function test_two_goings_on_each_start_the_count_of_tries_anew(): void
    {
        $rows = [['start', 'out', null], ...array_fill(0, 5, ['decide', null, 'node']), ['decide', 'judged', null]];
        $second = ['number' => 2, 'of' => 3];

        $this->assertSame([null, $second, null, $second, null, $second, null], $this->triedAgain($rows, wentOnAfter: [3, 5]));
    }

    /**
     * Plays a flow whose `summarize` is left by `error` and which a step `give_up` of the type fail ends, and returns
     * what its page says is not played again.
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $edges  from, port, to
     * @return list<string>
     */
    private function notAgain(array $edges, int $failures = 1): array
    {
        $registry = $this->app->make(Registry::class);
        $registry->node(new ClosureNode('does-summarize', self::failsFirst($failures)));
        $checks = 0;
        $registry->node(new ClosureNode('does-check', function () use (&$checks) {
            return new Outcome($checks++ === 0 ? 'again' : 'done', []);
        }, ['again', 'done'], ['again']));
        $registry->node(new ClosureNode('does-step', fn () => new Outcome('out', [])));
        $ids = array_values(array_unique(array_merge(...array_map(fn (array $edge) => [$edge[0], $edge[2]], $edges))));
        $version = $this->activated('not-again', array_map(fn (string $id) => match ($id) {
            'start' => ['id' => $id, 'type' => 'trigger.manual'],
            'summarize' => ['id' => $id, 'type' => 'does-summarize', 'config' => ['on_failure' => 'error']],
            'check' => ['id' => $id, 'type' => 'does-check'],
            'give_up' => ['id' => $id, 'type' => 'fail'],
            default => ['id' => $id, 'type' => 'does-step'],
        }, $ids), array_map(fn (array $edge) => ['from' => $edge[0], 'port' => $edge[1], 'to' => $edge[2]], $edges));
        $run = $this->play($version->fresh());
        $this->assertSame('ended', $run->failure);

        return $this->read($run)['go_on']['not_again'];
    }

    // Fails without: the steps after the failed one named, where only its port `error` leads to them.
    public function test_the_steps_of_the_error_branch_alone_are_not_played_again(): void
    {
        $this->maySendOn('runPlexus');

        $this->assertSame(['notify_editor'], $this->notAgain([
            ['start', 'out', 'summarize'],
            ['summarize', 'out', 'publish'],
            ['summarize', 'error', 'notify_editor'],
            ['notify_editor', 'out', 'give_up'],
        ]));
    }

    // Fails without: a step that the failed one also leads to by another port left out of `not_again`.
    public function test_a_step_where_branches_meet_again_may_be_played_again(): void
    {
        $this->maySendOn('runPlexus');

        $this->assertSame(['notify_editor'], $this->notAgain([
            ['start', 'out', 'summarize'],
            ['summarize', 'out', 'publish'],
            ['summarize', 'error', 'notify_editor'],
            ['notify_editor', 'out', 'publish'],
            ['publish', 'out', 'give_up'],
        ]));
    }

    // Fails without: a step that a loop leads back to left out of `not_again`.
    public function test_a_step_a_loop_leads_back_to_may_be_played_again(): void
    {
        $this->maySendOn('runPlexus');

        $this->assertSame([], $this->notAgain([
            ['start', 'out', 'tidy'],
            ['tidy', 'out', 'summarize'],
            ['summarize', 'out', 'check'],
            ['summarize', 'error', 'check'],
            ['check', 'again', 'tidy'],
            ['check', 'done', 'give_up'],
        ]));
    }

    // Fails without: the context and `shown` of a kept state left out of every answer.
    public function test_no_answer_holds_the_kept_state(): void
    {
        $this->maySendOn('approvePlexus');
        $run = $this->stopped();
        Halt::query()->sole()->update(['context' => ['secret' => 'quokka'], 'shown' => 'quokka']);

        foreach (['/plexus/api/runs', '/plexus/api/runs/'.$run->getKey()] as $address) {
            $this->assertStringNotContainsString('quokka', $this->getJson($address)->assertOk()->getContent(), $address);
        }
    }

    // Fails without: the verdicts and the kept states asked once a page, not once a row.
    public function test_the_list_asks_the_same_of_one_failed_run_and_of_many(): void
    {
        $this->maySendOn('runPlexus');
        $version = $this->decide();
        $connection = (new Run)->getConnection();
        $counts = [];
        $this->app->make(HaltedRuns::class)->verdicts(collect([$this->addRun($version, ['status' => 'failed'])]));

        foreach ([1, 40] as $total) {
            while (Run::count() < $total) {
                $this->addRun($version, ['status' => 'failed']);
            }
            Run::query()->get()->each(fn (Run $run) => Step::query()->firstOrCreate(
                ['run_id' => $run->getKey(), 'sequence' => 1],
                ['node_id' => 'decide', 'type' => 'agent', 'started_at' => now()],
            ));
            $connection->flushQueryLog();
            $connection->enableQueryLog();
            $this->getJson('/plexus/api/runs?flow=decide')->assertOk();
            $counts[] = count($connection->getQueryLog());
            $connection->disableQueryLog();
        }

        $this->assertSame($counts[0], $counts[1]);
    }

    // Fails without: the verdicts, the kept states, the callers and the threads each asked for once a page.
    public function test_the_list_asks_the_same_of_a_mixed_page_whatever_its_length(): void
    {
        $this->maySendOn('runPlexus', 'approvePlexus');
        $kept = $this->flow(['send' => self::fails()]);
        $this->asks();
        $this->thanks();
        $this->chatFlow();
        $connection = (new Run)->getConnection();
        $counts = [];

        foreach ([1, 4] as $of) {
            for ($i = count($counts) === 0 ? 0 : 1; $i < $of; $i++) {
                $this->play($kept);
                $this->plexus()->stop($this->thank(), 'bob');
                $this->thank();
                $this->say($this->plexus()->thread('chat', "room-{$i}"), 'boom');
            }
            $this->getJson('/plexus/api/runs')->assertOk();
            $connection->flushQueryLog();
            $connection->enableQueryLog();
            $this->getJson('/plexus/api/runs')->assertOk();
            $counts[] = count($connection->getQueryLog());
            $connection->disableQueryLog();
        }

        $this->assertSame($counts[0], $counts[1]);
    }

    // Fails without: the verdict's kept states used for the page, not read again.
    public function test_a_failed_runs_page_reads_the_kept_states_once(): void
    {
        $this->maySendOn('runPlexus');
        $run = $this->aStepFails();
        $connection = (new Run)->getConnection();
        Halt::migrated();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $this->read($run);

        $asked = array_filter(array_column($connection->getQueryLog(), 'query'), fn (string $sql) => str_contains($sql, 'plexus_halts'));
        $this->assertCount(1, $asked);
    }

    /** @return array<int, int> the number of the item of each step that says one, by the step's sequence */
    private static function itemsOf(array $run): array
    {
        return array_map(
            fn (array $step) => $step['item']['number'],
            array_filter(array_column($run['steps'], null, 'sequence'), fn (array $step) => isset($step['item'])),
        );
    }

    // Fails without: the item on each step of the loop, the skip on the one that was skipped, and how far the loop came
    public function test_a_run_through_a_loop_says_the_item_of_each_step_and_the_skipped_one(): void
    {
        $run = $this->read($this->over(3, $this->looping(
            ['summarize' => self::failsAt(2), 'translate' => null],
            ['item_fails' => 'skip'],
            ['publish' => null],
        )));

        $this->assertSame([2 => 1, 1, 1, 2, 2, 3, 3, 3], self::itemsOf($run));
        $this->assertSame(['loop' => 'each_item', 'number' => 2, 'of' => 3], $run['steps'][5]['item']);
        $this->assertSame([6 => true], array_column($run['steps'], 'skipped', 'sequence'));
        $this->assertSame(
            ['each_item' => ['number' => 3, 'of' => 3, 'skipped' => 1, 'ended' => true]],
            $run['loops'],
        );
    }

    // Fails without: no loop sent as an empty object, which the page reads by the loop's id
    public function test_a_run_with_no_loop_says_an_empty_object_of_loops(): void
    {
        $said = $this->getJson('/plexus/api/runs/'.$this->addRun($this->decide())->getKey())->assertOk();

        $this->assertStringContainsString('"loops":{}', $said->getContent());
    }

    // Fails without: the item of the failed step beside the offer to go on, and of the rows played once it was taken
    public function test_a_run_ended_after_a_skip_goes_on_in_the_item_of_the_skipped_step(): void
    {
        $this->maySendOn('runPlexus');
        $run = $this->over(3, $this->looping(
            ['summarize' => self::failsAt(2, 1), 'translate' => null],
            ['item_fails' => 'skip'],
            ['give_up' => ['fail']],
        ));
        $this->assertSame(['loop' => 'each_item', 'number' => 2, 'of' => 3], $this->read($run)['go_on']['item']);

        $this->work($this->sentOn($run));

        $said = $this->read($run);
        // The rows from the twelfth on are played again: `summarize` and `translate` of item 2, then item 3.
        $this->assertSame([12 => 2, 2, 3, 3, 3], array_slice(self::itemsOf($said), 8, preserve_keys: true));
        $this->assertSame(0, $said['loops']['each_item']['skipped']);
    }

    // Fails without: the item of a step the run has not come to, where a limit ended the run ahead of it
    public function test_a_run_that_a_limit_ended_in_an_item_goes_on_in_it(): void
    {
        $this->maySendOn('runPlexus');
        $waits = function (array $config, RunContext $context): Outcome {
            while ($context->get('nodes.each_item.number') === 2 && microtime(true) < $context->deadline) {
                usleep(10_000);
            }

            return new Outcome;
        };
        $version = $this->looping(['summarize' => $waits, 'translate' => null]);

        $goesOn = $this->read($this->over(3, $version, deadline: microtime(true) + 2.0))['go_on'];

        $this->assertSame(
            ['translate', ['loop' => 'each_item', 'number' => 2, 'of' => 3]],
            [$goesOn['step'], $goesOn['item']],
        );
    }

    // Fails without: no item where the page names no step to go on from, though the state kept before has a row
    public function test_a_going_on_that_broke_off_in_an_item_says_no_step_and_no_item(): void
    {
        $this->maySendOn('runPlexus');
        $job = null;
        $breaksOff = function (array $config, RunContext $context) use (&$job): Outcome {
            if ($context->get('nodes.each_item.number') === 2) {
                $job === null ? throw new \RuntimeException('no') : $job->failed(null);
            }

            return new Outcome;
        };
        $run = $this->over(3, $this->looping(['summarize' => $breaksOff]));
        $job = $this->sentOn($run);
        $this->work($job);

        $goesOn = $this->read($run->fresh())['go_on'];

        $this->assertSame([false, null], [$goesOn['can'], $goesOn['step']]);
        $this->assertArrayNotHasKey('item', $goesOn);
    }

    // Fails without: the item on a wait, and on the offer that puts a stopped run back to it
    public function test_a_run_that_waits_in_an_item_says_it_and_so_does_its_going_on(): void
    {
        $this->maySendOn('approvePlexus');
        $run = $this->over(3, $this->looping(
            ['review' => ['approval', ['question' => 'Publish this?', 'show' => 'It.'], 'yes'], 'write' => null],
            edges: ['review.no write', 'review.none write', 'review.exhausted write'],
        ));
        $this->takenOn($run);
        $item = ['loop' => 'each_item', 'number' => 2, 'of' => 3];

        $said = $this->read($run);
        $this->assertSame([1, 2], array_column(array_column($said['waits'], 'item'), 'number'));
        $this->assertSame(['number' => 2, 'of' => 3, 'skipped' => 0, 'ended' => false], $said['loops']['each_item']);

        $this->assertSame($item, $this->read($this->plexus()->stop($run->fresh(), 'bob'))['go_on']['item']);
    }

    // Fails without: the items told from the rows the page has read, and no query for each
    public function test_the_page_of_a_loop_asks_the_same_whatever_its_items(): void
    {
        $version = $this->looping(['write' => self::failsAt(2)], ['item_fails' => 'skip', 'at_most' => 40]);
        $connection = (new Run)->getConnection();
        $this->read($this->over(1, $version));
        $counts = [];

        foreach ([2, 40] as $stories) {
            $run = $this->over($stories, $version);
            $connection->flushQueryLog();
            $connection->enableQueryLog();
            $this->read($run);
            $counts[] = count($connection->getQueryLog());
            $connection->disableQueryLog();
        }

        $this->assertSame($counts[0], $counts[1]);
    }
}
