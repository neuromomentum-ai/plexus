<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use NeuroMomentum\Plexus\Mail\FailuresMail;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Tests\Support\EndedRuns;
use NeuroMomentum\Plexus\Tests\TestCase;

/** The mail of the runs of a flow that failed after a failure was mailed: its words, its rows and its cap. */
class FailuresMailTest extends TestCase
{
    use EndedRuns;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['plexus.queue.connection' => 'database', 'mail.default' => 'array']);
        config(['app.timezone' => 'Europe/Vilnius']);
    }

    /**
     * Runs of one flow that each failed at the step `send`, at these local times.
     *
     * @return EloquentCollection<int, Run>
     */
    private function failedAt(string ...$times): EloquentCollection
    {
        $version = $this->flow(['send' => self::fails()]);
        $runs = new EloquentCollection;
        foreach ($times as $time) {
            $this->travelTo(Carbon::parse($time, 'Europe/Vilnius')->utc());
            $runs->push($this->play($version)->fresh());
        }

        return $runs;
    }

    private function mailOf(EloquentCollection $runs): FailuresMail
    {
        return new FailuresMail($runs->first()->flow, 5411, $runs);
    }

    private function textOf(FailuresMail $mail): string
    {
        Mail::mailer('array')->to('editor@example.com')->send($mail);

        $sent = Mail::mailer('array')->getSymfonyTransport()->messages()->last();

        return (string) $sent->getOriginalMessage()->getTextBody();
    }

    // Fails without: the subject, the pill, the lead of one day and a row for each run with its time alone.
    public function test_the_runs_of_one_day_are_listed_with_their_times(): void
    {
        $runs = $this->failedAt(
            '2026-12-26 06:07', '2026-12-26 06:12', '2026-12-26 06:17', '2026-12-26 06:22', '2026-12-26 06:27',
        );
        $mail = $this->mailOf($runs);
        $name = $runs->first()->flow->name;

        $html = $mail->render();

        $this->assertSame("5 more runs of {$name} failed", $mail->subject);
        foreach ([
            "5 more runs of {$name} failed", 'Runs failed',
            'Since the mail about run 5411, between 06:07 and 06:27 EET on 2026-12-26.',
        ] as $part) {
            $this->assertStringContainsString('>'.$part.'<', $html);
        }
        $times = array_column($mail->viewData['rows'], 'failed_at');
        $this->assertSame(['06:07', '06:12', '06:17', '06:22', '06:27'], $times);
        $this->assertSame($runs->modelKeys(), array_column($mail->viewData['rows'], 'run'));
        $this->assertStringContainsString('href="http://localhost/plexus/runs/'.$runs->last()->getKey().'"', $html);
        $this->assertStringNotContainsString('The table shows', $html);
    }

    // Fails without: the singular subject and the lead with `at`.
    public function test_one_run_is_one_more_run_at_its_time(): void
    {
        $runs = $this->failedAt('2026-12-26 06:07');
        $mail = $this->mailOf($runs);

        $html = $mail->render();

        $this->assertSame("1 more run of {$runs->first()->flow->name} failed", $mail->subject);
        $this->assertStringContainsString('>Since the mail about run 5411, at 06:07 EET on 2026-12-26.<', $html);
    }

    // Fails without: the day in the lead and in the rows where the runs fall on two days.
    public function test_runs_on_two_days_name_the_day(): void
    {
        $mail = $this->mailOf($this->failedAt('2026-12-26 23:52', '2026-12-27 00:41'));

        $html = $mail->render();

        $this->assertStringContainsString(
            '>Since the mail about run 5411, between 2026-12-26 23:52 and 2026-12-27 00:41 EET.<',
            $html,
        );
        $this->assertSame(['2026-12-26 23:52', '2026-12-27 00:41'], array_column($mail->viewData['rows'], 'failed_at'));
    }

    // Fails without: the table capped at per_mail, the count of the rest, and 50 where per_mail is under 1.
    public function test_the_table_is_capped_and_says_how_many_more_failed(): void
    {
        config(['plexus.digest.per_mail' => 50]);
        $run = $this->failedAt('2026-12-26 06:02')->first();
        $runs = new EloquentCollection(array_fill(0, 262, $run));

        $mail = $this->mailOf($runs);

        $html = $mail->render();

        $this->assertCount(50, $mail->viewData['rows']);
        $this->assertSame("262 more runs of {$run->flow->name} failed", $mail->subject);
        $capped = 'The table shows the first 50. 212 more runs failed in that hour, '
            .'and the button below opens them all.';
        $this->assertStringContainsString(">{$capped}<", $html);

        config(['plexus.digest.per_mail' => 0]);
        $mail = $this->mailOf($runs);
        $mail->render();
        $this->assertCount(50, $mail->viewData['rows']);
    }

    // Fails without: the button to the flow's failed runs.
    public function test_the_button_opens_the_failed_runs_of_the_flow(): void
    {
        $runs = $this->failedAt('2026-12-26 06:07');
        $mail = $this->mailOf($runs);

        $html = $mail->render();

        $address = 'http://localhost/plexus/runs?flow='.$runs->first()->flow->slug.'&status=failed';
        $this->assertSame($address, $mail->viewData['link']);
        $this->assertStringContainsString('href="'.e($address).'"', $html);
        $this->assertStringContainsString('>Open the runs that failed</a>', $html);
    }

    // Fails without: plain numbers, the note and the shorter capped line with the dashboard off, or a lead read from
    // the rows shown alone.
    public function test_with_the_dashboard_off_there_are_no_links(): void
    {
        Route::setRoutes(new RouteCollection);
        config(['plexus.digest.per_mail' => 1]);
        $mail = $this->mailOf($this->failedAt('2026-12-26 06:07', '2026-12-26 06:12'));

        $html = $mail->render();

        $this->assertStringNotContainsString('href=', $html);
        $this->assertStringNotContainsString('Open the runs that failed', $html);
        $this->assertStringContainsString(
            '>This application\'s Plexus dashboard is off, so this mail has no link.<',
            $html,
        );
        $this->assertStringContainsString('between 06:07 and 06:12 EET', $html);
        $this->assertStringContainsString('>The table shows the first 1. 1 more run failed in that hour.<', $html);
    }

    // Fails without: the text view with a line for each run.
    public function test_the_plain_text_part_holds_each_row(): void
    {
        $runs = $this->failedAt('2026-12-26 06:07', '2026-12-26 06:12');
        [$first, $second] = $runs->modelKeys();
        $slug = $runs->first()->flow->slug;

        $this->assertSame(implode("\n", [
            "2 more runs of {$runs->first()->flow->name} failed",
            '',
            'Since the mail about run 5411, between 06:07 and 06:12 EET on 2026-12-26.',
            '',
            'Run | Step | Failure | Failed at',
            "{$first} | send | an error in a node | 06:07",
            "{$second} | send | an error in a node | 06:12",
            '',
            "http://localhost/plexus/runs?flow={$slug}&status=failed",
            '',
            'Sent by Plexus in '.config('app.name').'.',
            'You get this mail because your address is among those told about runs that fail.',
        ]), rtrim($this->textOf($this->mailOf($runs)), "\n"));
    }

    // Fails without: `{{ }}` for the flow's name in the HTML view.
    public function test_a_flows_name_is_escaped_in_the_html(): void
    {
        $runs = $this->failedAt('2026-12-26 06:07');
        $runs->first()->flow->update(['name' => '<News>']);

        $html = $this->mailOf($runs)->render();

        $this->assertStringNotContainsString('<News>', $html);
        $this->assertStringContainsString('>1 more run of &lt;News&gt; failed<', $html);
    }

    // Fails without: a variable a host's view reads, under its name.
    public function test_a_hosts_view_that_reads_the_variables_renders(): void
    {
        $runs = $this->failedAt('2026-12-26 06:07');
        View::prependNamespace('plexus', __DIR__.'/../fixtures/views/host');

        $html = $this->mailOf($runs)->render();

        $this->assertStringContainsString("1 more of {$runs->first()->flow->name}", $html);
        $this->assertStringContainsString('after run 5411. Since the mail about run 5411', $html);
        $this->assertStringContainsString('send an error in a node 06:07', $html);
        $this->assertStringContainsString('1 shown, 0 more', $html);
    }
}
