<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ApprovalFlow;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The built-in delay node: a run waits its set time and goes on by its one port. */
class DelayNodeTest extends TestCase
{
    use ApprovalFlow;
    use RefreshDatabase;

    // Fails without: the delay's wait for a time, and its goes-on by out
    public function test_a_delay_waits_its_time_and_goes_on_by_out()
    {
        $this->freezeSecond();
        $this->later();

        $run = $this->app->make(Plexus::class)->run('later', ['text' => 'Hi']);

        $this->assertSame('waiting', $run->status);
        $wait = $this->waitOf($run);
        $due = now()->addSeconds(7200);
        $this->assertSame('time', $wait->kind);
        $this->assertNull($wait->shown);
        $this->assertTrue($wait->due_at->equalTo($due));
        $until = $due->utc()->toIso8601String();
        $this->assertSameStored(['until' => $until], Step::where('run_id', $run->getKey())->where('node_id', 'wait')->firstOrFail()->input);

        $this->travel(2)->hours();
        $this->answeredByHand($wait, 'passed');
        $this->assertTrue($this->app->make(Interpreter::class)->resume($this->claimedByHand($wait), $wait));

        $stored = $run->fresh();
        $this->assertSame('done', $stored->status);
        $this->assertSame('done', $stored->output['ended_at']);
        $step = Step::where('run_id', $run->getKey())->where('node_id', 'wait')->firstOrFail();
        $this->assertSame('out', $step->port);
        $this->assertSameStored(['until' => $until, 'waited_seconds' => 7200], $step->output);
    }

    // Fails without: the moment a delay gives WaitFor::time() put in the application's zone
    public function test_a_delay_waits_its_time_on_an_application_that_is_not_in_utc()
    {
        $before = date_default_timezone_get();
        config(['app.timezone' => 'Europe/Vilnius']);
        date_default_timezone_set('Europe/Vilnius');
        try {
            $this->travelTo(now()->setDateTime(2027, 1, 15, 9, 0));
            $this->later();
            $due = $this->waitOf($this->app->make(Plexus::class)->run('later', ['text' => 'Hi']))->due_at->getTimestamp();
        } finally {
            date_default_timezone_set($before);
        }

        $this->assertSame(gmmktime(9, 0, 0, 1, 15, 2027), $due);
    }

    public static function lengths(): array
    {
        return [
            'absent' => [null, false], 'empty' => ['', false], 'an integer' => [2, false], 'zero' => ['0 minutes', false],
            'weeks' => ['2 weeks', false], 'past the limit in days' => ['31 days', false],
            'past the limit in minutes' => ['43201 minutes', false], 'a fraction' => ['1.5 hours', false], 'a word' => ['soon', false],
            '1 minute' => ['1 minute', true], '2 hours' => ['2 hours', true], 'padded' => [' 1 day ', true],
            '30 days' => ['30 days', true], '720 hours' => ['720 hours', true], '43200 minutes' => ['43200 minutes', true],
        ];
    }

    // Fails without: the bounds of 1 minute and 30 days.
    #[DataProvider('lengths')]
    public function test_the_length_of_a_delay_is_required_and_bounded(mixed $for, bool $allowed)
    {
        $config = $for === null ? [] : ['for' => $for];

        $this->assertSame(
            $allowed ? [] : ['for must be a whole number of minutes, hours or days, from 1 minute to 30 days, as "2 hours"'],
            $this->app->make(Registry::class)->nodeType('delay')->problems($config),
        );
    }

    // Fails without: the registration of delay at version 1, as a type that calls no model
    public function test_a_delay_is_registered_at_version_one_and_calls_no_model()
    {
        $registry = $this->app->make(Registry::class);

        $this->assertTrue($registry->has('delay'));
        $this->assertSame('1', $registry->versions()['node:delay']);
        $this->assertFalse($registry->nodeType('delay')->callsModel());
        $this->assertSame(['for'], array_column($registry->nodeType('delay')->form(), 'key'));
    }
}
