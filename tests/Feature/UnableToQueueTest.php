<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\HookedFlow;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** What the host says of why no run can be queued from the dashboard's "Run now", and that nothing else asks it. */
class UnableToQueueTest extends TestCase
{
    use HookedFlow;
    use RefreshDatabase;
    use ScheduledFlow;

    private function registry(): Registry
    {
        return $this->app->make(Registry::class);
    }

    public function test_none_registered_says_nothing(): void
    {
        $this->assertNull($this->registry()->whyUnableToQueue());
    }

    public function test_a_sentence_is_the_reason(): void
    {
        $this->app->make(Plexus::class)->unableToQueue(fn () => 'No worker runs here.');

        $this->assertSame('No worker runs here.', $this->registry()->whyUnableToQueue());
    }

    public function test_a_reason_keeps_the_blanks_around_it_as_the_host_wrote_them(): void
    {
        $this->app->make(Plexus::class)->unableToQueue(fn () => "  No worker runs here.\n");

        $this->assertSame("  No worker runs here.\n", $this->registry()->whyUnableToQueue(), 'Blanks are only read: the text is the host\'s, untrimmed.');
    }

    /** @return array<string, array{0: \Closure}> */
    public static function answersThatAreNoReason(): array
    {
        return [
            'an empty string' => [fn () => ''],
            'blanks' => [fn () => '   '],
            'a line break' => [fn () => "\n"],
            'tabs and line breaks' => [fn () => "\t\r\n "],
            'null' => [fn () => null],
            'a number' => [fn () => 7],
            'a list' => [fn () => ['x']],
        ];
    }

    #[DataProvider('answersThatAreNoReason')]
    public function test_anything_but_a_string_with_more_than_blanks_is_no_reason(\Closure $why): void
    {
        $this->app->make(Plexus::class)->unableToQueue($why);

        $this->assertNull($this->registry()->whyUnableToQueue());
    }

    public function test_a_closure_that_throws_is_let_out(): void
    {
        $this->app->make(Plexus::class)->unableToQueue(fn () => throw new \RuntimeException('down'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('down');
        $this->registry()->whyUnableToQueue();
    }

    public function test_the_two_registrations_are_apart(): void
    {
        $plexus = $this->app->make(Plexus::class);

        $plexus->unableToQueue(fn () => 'A');
        $this->assertNull($this->registry()->whyUnableToEvaluate());

        $this->app->forgetInstance(Registry::class);
        $this->app->forgetInstance(Plexus::class);
        $this->app->make(Plexus::class)->unableToEvaluate(fn () => 'B');
        $this->assertNull($this->registry()->whyUnableToQueue());
        $this->assertSame('B', $this->registry()->whyUnableToEvaluate());
    }

    public function test_only_run_now_asks_why_nothing_can_be_queued(): void
    {
        Queue::fake();
        $asked = 0;
        $this->app->make(Plexus::class)->unableToQueue(function () use (&$asked) {
            $asked++;

            return 'No worker runs here.';
        });

        $this->scheduled([$this->entry('monday-morning', '0 8 * * 1')], [], 'trigger.schedule', 'timed');
        $this->hooked();
        [, $token] = $this->token();

        $this->app->make(Plexus::class)->queue('decide', ['text' => 'Hi']);
        $this->assertSame(0, Artisan::call('plexus:run', ['flow' => 'decide', '--input' => 'hi', '--queue' => true]));
        [$code] = $this->tick('2026-12-07 06:00:30');
        $answer = $this->hook('decide', $token);

        $this->assertSame(0, $code);
        $this->assertSame(202, $answer->getStatusCode());
        $this->assertSame(4, Run::count(), 'Each of the four asked for a run, and none was refused for the host\'s reason.');
        $this->assertSame(0, $asked);
    }
}
