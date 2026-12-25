<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\CaseAnswers;
use NeuroMomentum\Plexus\Exceptions\InvalidSettings;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Message;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

class FencesTest extends TestCase
{
    use RefreshDatabase;

    private function imported(): Version
    {
        return $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
    }

    private function fake(): FakeCaller
    {
        $fake = new FakeCaller(
            new AgentResult('', ['kind' => 'answer', 'lang' => 'en', 'text' => 'Hello.'], [], 'stop', new Usage('anthropic', 'm1', 1, 1)),
        );
        $this->app->instance(Caller::class, $fake);

        return $fake;
    }

    private function refusing(string $reason): void
    {
        $this->app->instance(Fences::class, new class($reason) extends Fences
        {
            public function __construct(private readonly string $reason) {}

            public function check(Flow $flow, Version $version, ?Thread $thread, ?string $caller, ?string $tag): ?Refusal
            {
                return $this->refuse($flow, $this->reason);
            }
        });
    }

    public function test_a_flow_without_settings_is_never_refused()
    {
        $version = $this->imported();

        $this->assertNull($this->app->make(Fences::class)->check($version->flow, $version, null, 'a', null));
        $this->assertSame([], $version->flow->settings);
        $this->assertSame('x', $version->flow->setting('budget.day', 'x'));
    }

    public function test_a_setting_is_read_by_its_dot_path()
    {
        $flow = $this->imported()->flow;
        // A whole budget: a flow refuses to store a malformed one.
        $flow->update(['settings' => ['budget' => ['day' => 2.5, 'month' => 10, 'currency' => 'EUR', 'usd_rate' => 0.9]]]);

        $this->assertSame(2.5, $flow->fresh()->setting('budget.day'));
        $this->assertNull($flow->fresh()->setting('budget.week'));
    }

    public function test_a_run_stores_its_caller_and_tag()
    {
        $this->fake();
        $version = $this->imported();

        $run = $this->app->make(Plexus::class)->run('decide', ['text' => 'Hi'], null, $version, '203.0.113.9', 'draft');

        $this->assertSame('done', $run->status);
        $stored = Run::find($run->getKey());
        $this->assertSame('203.0.113.9', $stored->caller);
        $this->assertSame('draft', $stored->tag);
    }

    public function test_a_refused_run_is_unsaved_makes_no_call_and_carries_the_settings_text()
    {
        $fake = $this->fake();
        $version = $this->imported();
        $version->flow->update(['settings' => ['refused' => ['budget' => 'Back tomorrow.']]]);
        $this->refusing('budget');
        $thread = $this->app->make(Plexus::class)->thread('decide', 'k');

        $run = $this->app->make(Plexus::class)->run('decide', ['text' => 'Hi'], $thread, $version, 'who', 'draft');

        $this->assertFalse($run->exists);
        $this->assertSame('refused', $run->status);
        $this->assertSame('budget', $run->failure);
        $this->assertSame(['text' => 'Back tomorrow.'], $run->output);
        $this->assertSame($version->flow->getKey(), $run->flow_id);
        $this->assertSame($version->getKey(), $run->version_id);
        $this->assertSame('who', $run->caller);
        $this->assertSame('draft', $run->tag);
        $this->assertSame([], $fake->specs);
        $this->assertSame(0, Run::count());
        $this->assertSame(0, Message::count());
    }

    public function test_a_reason_the_settings_do_not_name_has_empty_text()
    {
        $this->fake();
        $version = $this->imported();
        $this->refusing('rate');

        $run = $this->app->make(Plexus::class)->run('decide', ['text' => 'Hi'], null, $version);

        $this->assertSame('refused', $run->status);
        $this->assertSame(['text' => ''], $run->output);
    }

    public function test_the_time_limit_gives_a_thread_run_a_deadline()
    {
        $version = $this->imported();
        $version->flow->update(['settings' => ['time_limit' => 30]]);
        $seen = [];
        $interpreter = new class($this->app->make(Registry::class), $seen) extends Interpreter
        {
            public function __construct($registry, public array &$seen)
            {
                parent::__construct($registry);
            }

            public function run(Version $version, array $input, ?Thread $thread = null, string $trigger = 'manual', ?float $deadline = null, array $attributes = [], bool $budgeted = false, ?CaseAnswers $answers = null): Run
            {
                $this->seen[] = $deadline;

                return new Run;
            }
        };
        $plexus = new Plexus($this->app->make(Registry::class), $this->app->make(Portable::class), $interpreter);
        $thread = $plexus->thread('decide');

        $before = microtime(true);
        $plexus->run('decide', ['text' => 'a'], $thread, $version);
        $plexus->run('decide', ['text' => 'a'], null, $version);

        $this->assertGreaterThanOrEqual($before + 30, $seen[0]);
        $this->assertLessThan($before + 35, $seen[0]);
        $this->assertNull($seen[1]);
    }

    public function test_settings_problems_name_every_fault()
    {
        $problems = Flow::settingsProblems([
            'mystery' => 1,
            'limits' => [['name' => '', 'max' => 0, 'per_hours' => 'x', 'by' => 'ip', 'tag' => 5]],
            'budget' => ['day' => 0, 'month' => 'x', 'currency' => '', 'usd_rate' => -1],
            'breaker' => ['failures' => 0, 'window_minutes' => 1],
            'time_limit' => 601,
            'refused' => ['rate' => 1, 'other' => 'x'],
        ]);

        $this->assertContains('settings.mystery is not a known key', $problems);
        $this->assertContains('settings.limits.0.name must be a non-empty string', $problems);
        $this->assertContains('settings.limits.0.max must be an integer of at least 1', $problems);
        $this->assertContains('settings.limits.0.per_hours must be an integer of at least 1', $problems);
        $this->assertContains('settings.limits.0.by must be caller or thread', $problems);
        $this->assertContains('settings.limits.0.tag must be a string', $problems);
        $this->assertContains('settings.budget.day must be a number above 0', $problems);
        $this->assertContains('settings.budget.month must be a number above 0', $problems);
        $this->assertContains('settings.budget.currency must be a non-empty string', $problems);
        $this->assertContains('settings.budget.usd_rate must be a number above 0', $problems);
        $this->assertContains('settings.breaker.failures must be an integer of at least 1', $problems);
        $this->assertContains('settings.breaker.rest_minutes must be an integer of at least 1', $problems);
        $this->assertContains('settings.time_limit must be an integer from 1 to 600', $problems);
        $this->assertContains('settings.refused.rate must be a string', $problems);
        $this->assertContains('settings.refused.other is not a known reason', $problems);
    }

    // Fails without: the check of `chain_budget` in Settings
    #[TestWith([0, false])]
    #[TestWith([-1, false])]
    #[TestWith(['0.5', false])]
    #[TestWith([null, false])]
    #[TestWith([[], false])]
    #[TestWith([true, false])]
    #[TestWith([0.5, true])]
    #[TestWith([3, true])]
    public function test_a_chain_budget_is_a_number_above_nothing(mixed $written, bool $sound): void
    {
        $this->assertSame($sound ? [] : ['settings.chain_budget must be a number above 0'], Flow::settingsProblems(['chain_budget' => $written]));
    }

    public function test_a_valid_settings_object_has_no_problems()
    {
        $this->assertSame([], Flow::settingsProblems([
            'limits' => [['name' => 'ask', 'max' => 10, 'per_hours' => 24, 'by' => 'caller', 'tag' => 'draft']],
            'budget' => ['day' => 1, 'month' => 10.5, 'currency' => 'EUR', 'usd_rate' => 0.9],
            'breaker' => ['failures' => 5, 'window_minutes' => 5, 'rest_minutes' => 5],
            'time_limit' => 35,
            'refused' => ['rate' => 'Slow down.', 'budget' => 'Later.', 'resting' => 'Resting.', 'unpriced' => 'No.'],
        ]));
        $this->assertSame([], Flow::settingsProblems([]));
    }

    public function test_settings_written_from_php_are_checked_on_save_and_a_fault_stores_nothing()
    {
        $flow = $this->imported()->flow;
        $flow->update(['settings' => ['time_limit' => 35]]);

        try {
            $flow->update(['settings' => ['time_limit' => '35', 'budget' => ['day' => 1]]]);
            $this->fail('Malformed settings were saved.');
        } catch (InvalidSettings $error) {
            $this->assertContains('settings.time_limit must be an integer from 1 to 600', $error->problems());
            $this->assertContains('settings.budget.month must be a number above 0', $error->problems());
        }

        $this->assertSame(['time_limit' => 35], $flow->fresh()->settings);
        $this->expectException(InvalidSettings::class);
        Flow::create(['slug' => 'other', 'name' => 'Other', 'settings' => ['limits' => 'many']]);
    }

    public function test_null_or_absent_settings_are_saved()
    {
        $this->assertSame([], Flow::create(['slug' => 'plain', 'name' => 'Plain'])->fresh()->settings);
        $flow = Flow::create(['slug' => 'empty', 'name' => 'Empty', 'settings' => null]);
        $this->assertNull($flow->fresh()->settings);
        $this->assertNull($this->app->make(Fences::class)->check($flow, $this->imported(), null, 'a', null));
    }
}
