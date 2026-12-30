<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use NeuroMomentum\Plexus\Mail\FailedMail;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Redaction\Redactor;
use NeuroMomentum\Plexus\Tests\Support\EndedRuns;
use NeuroMomentum\Plexus\Tests\Support\LoopingFlow;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/** The mail of one failed run: its words, its facts, the run's error and what it leaves out. */
class FailedMailTest extends TestCase
{
    use EndedRuns;
    use LoopingFlow;
    use RefreshDatabase;

    private const string FOOT = 'You get this mail because your address is among those told about runs that fail.';

    private const string GO_ON = 'Nothing in this mail sends the run on. You press "Go on" on its page.';

    protected function setUp(): void
    {
        parent::setUp();
        config(['plexus.queue.connection' => 'database', 'mail.default' => 'array']);
    }

    private function mailOf(Run $run): FailedMail
    {
        return new FailedMail($run->fresh());
    }

    private function textOf(FailedMail $mail): string
    {
        Mail::mailer('array')->to('editor@example.com')->send($mail);

        $sent = Mail::mailer('array')->getSymfonyTransport()->messages()->last();

        return (string) $sent->getOriginalMessage()->getTextBody();
    }

    private function withError(Run $run, ?string $error): Run
    {
        Run::query()->whereKey($run->getKey())->update(['error' => $error]);

        return $run;
    }

    private function failsAtALaterStepAsItWentOn(): Run
    {
        $played = 0;
        $run = $this->play($this->flow([
            'send' => function () use (&$played) {
                return ++$played === 1 ? throw new \RuntimeException('no') : new Outcome('out', []);
            },
            'publish' => self::fails(),
        ]));
        $this->work($this->sentOn($run));

        return $run;
    }

    public static function mails(): array
    {
        return [
            'failed at a step' => [
                'aStepFails', 'Run failed: {flow}, at the step send', 'A run of {flow} failed',
                'It failed at the step send, and the steps after it did not run.',
            ],
            'ended by a step' => [
                'endedWithNoFailedStep', 'Run failed: {flow}, ended by the step give_up', 'A run of {flow} failed',
                'The step give_up ended it as failed.',
            ],
            'no step to name' => ['atTheLimitOfSteps', 'Run failed: {flow}', 'A run of {flow} failed', null],
            'failed again, gone on from a step' => [
                'failsAtALaterStepAsItWentOn', 'Run failed again: {flow}, at the step publish',
                'A run of {flow} failed again', 'It went on from the step send and failed at the step publish.',
            ],
        ];
    }

    // Fails without: the subject, heading and lead the case is named for.
    #[DataProvider('mails')]
    public function test_each_way_a_run_fails_has_its_subject_heading_and_lead(
        string $failure,
        string $subject,
        string $heading,
        ?string $lead,
    ): void {
        $run = $this->{$failure}();
        $name = $run->flow->name;
        $mail = $this->mailOf($run);

        $html = $mail->render();

        $this->assertSame(str_replace('{flow}', $name, $subject), $mail->subject);
        $this->assertStringContainsString('>'.str_replace('{flow}', $name, $heading).'<', $html);
        if ($lead === null) {
            $this->assertDoesNotMatchRegularExpression('#failed at the step|ended it as failed#', $html);
        } else {
            $this->assertStringContainsString('>'.$lead.'<', $html);
        }
    }

    private function failsInAnItem(): Run
    {
        return $this->over(12, $this->looping(['summarize' => self::failsAt(7), 'translate' => null]));
    }

    private function failsInAnItemAgain(): Run
    {
        $run = $this->failsInAnItem();
        $this->work($this->sentOn($run));

        return $run;
    }

    private function endedInAnItem(): Run
    {
        return $this->over(3, $this->looping(
            ['write' => [self::failsAt(2), ['on_failure' => 'error'], 'error'], 'give_up' => ['fail', [], null]],
            ['gives' => 'nodes.write.text'],
            edges: ['write.out each_item'],
        ));
    }

    private function endedAfterTheLoop(): Run
    {
        $version = $this->looping(['write' => self::failsAt(2)], ['item_fails' => 'skip'], ['give_up' => ['fail']]);

        return $this->over(3, $version);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function mailsOfALoop(): array
    {
        return [
            'failed in an item' => ['failsInAnItem', 'It failed at the step summarize at item 7 of 12 of the loop '
                .'each_item, and the steps after it did not run.'],
            'failed in an item again' => ['failsInAnItemAgain', 'It went on from the step summarize and failed at the '
                .'step summarize at item 7 of 12 of the loop each_item.'],
            'ended by a step in an item' => [
                'endedInAnItem', 'The step give_up ended it as failed at item 2 of 3 of the loop each_item.',
            ],
            'ended by a step after the loop' => ['endedAfterTheLoop', 'The step give_up ended it as failed.'],
        ];
    }

    // Fails without: the item of the step that failed or ended the run, in the HTML and in the text
    #[DataProvider('mailsOfALoop')]
    public function test_the_lead_names_the_item_of_the_step(string $failure, string $lead): void
    {
        $run = $this->{$failure}();

        $this->assertStringContainsString(">{$lead}<", $this->mailOf($run)->render());
        $this->assertStringContainsString("\n{$lead}\n", $this->textOf($this->mailOf($run)));
    }

    // Fails without: the ending, the try and the item told from the same rows
    #[TestWith(['failsInAnItemAgain'])]
    #[TestWith(['endedInAnItem'])]
    public function test_the_mail_reads_the_step_rows_once(string $failure): void
    {
        $run = $this->{$failure}();
        $connection = $run->getConnection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $this->mailOf($run)->render();

        $asked = array_column($connection->getQueryLog(), 'query');
        // The verdict on going on asks two more of the table, neither for the node and the port of a row.
        $this->assertCount(1, preg_grep('/port.* from .plexus_steps/', $asked));
    }

    // Fails without: the output read of a loop's own rows alone, whatever the other steps gave
    public function test_the_mail_reads_what_the_loop_gave_and_no_other_step(): void
    {
        $run = $this->failsInAnItem();
        $read = [];
        Step::retrieved(function (Step $step) use (&$read) {
            if ($step->output !== null) {
                $read[$step->node_id] = true;
            }
        });

        $this->mailOf($run)->render();

        $this->assertSame(['each_item'], array_keys($read));
    }

    // Fails without: an ending by a step read before the going on, and no step to go on from read as a plain failure.
    public function test_the_lead_of_a_run_that_went_on(): void
    {
        $this->assertSame('The step give_up ended it as failed.', FailedMail::lead('give_up', true, 'send'));
        $this->assertSame(
            'It failed at the step send, and the steps after it did not run.',
            FailedMail::lead('send', false, null),
        );
    }

    // Fails without: the facts in their order, `Tried` above one try only and `Step` where one is named only.
    public function test_the_facts_stand_in_order_and_leave_out_what_does_not_apply(): void
    {
        $this->assertSame([
            'Flow' => 'News', 'Failed at' => 'then', 'Step' => 'draft', 'Failure' => 'stopped', 'Tried' => '3 times',
            'Started by' => 'a mail', 'Run' => 7,
        ], FailedMail::facts('News', 'then', 'draft', 'stopped', 3, 'a mail', 7));
        $this->assertSame(
            ['Flow', 'Failed at', 'Failure', 'Started by', 'Run'],
            array_keys(FailedMail::facts('News', 'then', null, 'stopped', 1, 'a mail', 7)),
        );
    }

    // Fails without: the number of the try that failed, read from the run.
    public function test_a_run_whose_step_was_tried_three_times_says_so(): void
    {
        $this->assertStringContainsString("\nTried: 3 times\n", $this->textOf($this->mailOf($this->failsThreeTimes())));
    }

    // Fails without: the text view, and the time in the application's zone.
    public function test_the_plain_text_part_holds_the_facts_the_error_and_the_address(): void
    {
        config(['app.timezone' => 'Europe/Vilnius']);
        $this->travelTo(Carbon::parse('2026-12-26 04:02:00', 'UTC'));
        $run = $this->aStepFails();

        $this->assertSame(implode("\n", [
            "A run of {$run->flow->name} failed",
            '',
            'It failed at the step send, and the steps after it did not run.',
            '',
            "Flow: {$run->flow->name}",
            'Failed at: 2026-12-26 06:02 EET',
            'Step: send',
            'Failure: an error in a node',
            "Started by: the application's code or the console",
            'Run: '.$run->getKey(),
            '',
            'The error',
            $run->fresh()->error,
            '',
            'http://localhost/plexus/runs/'.$run->getKey(),
            '',
            self::GO_ON,
            '',
            'Sent by Plexus in '.config('app.name').'.',
            self::FOOT,
        ]), rtrim($this->textOf($this->mailOf($run)), "\n"));
    }

    // Fails without: the pill, the button that opens the run, and the foot that says why the mail came.
    public function test_the_html_has_its_pill_its_button_and_its_foot(): void
    {
        $run = $this->aStepFails();

        $html = $this->mailOf($run)->render();

        $this->assertStringContainsString('>Run failed<', $html);
        $this->assertStringContainsString('>Open run '.$run->getKey().'</a>', $html);
        $this->assertStringContainsString('>'.self::FOOT.'<', $html);
    }

    // Fails without: the go-on sentence only where the run can go on.
    public function test_the_go_on_sentence_stands_only_where_the_run_can_go_on(): void
    {
        $goesOn = $this->aStepFails();
        $ended = $this->endedWithNoFailedStep();

        $this->assertStringContainsString('>'.e(self::GO_ON).'<', $this->mailOf($goesOn)->render());
        $this->assertStringNotContainsString('sends the run on', $this->mailOf($ended)->render());
    }

    // Fails without: the label of the block for a run a step ended.
    public function test_a_run_a_step_ended_shows_what_the_step_said(): void
    {
        $run = $this->withError($this->endedWithNoFailedStep(), 'No source answered.');

        $html = $this->mailOf($run)->render();

        $this->assertStringContainsString('>What the step said<', $html);
        $this->assertStringNotContainsString('>The error<', $html);
    }

    // Fails without: the sentence in place of the block.
    public function test_a_failed_run_with_no_error_says_that_none_was_recorded(): void
    {
        $mail = $this->mailOf($this->withError($this->aStepFails(), ''));

        $html = $mail->render();

        $this->assertStringContainsString('>No error was recorded.<', $html);
        $this->assertStringNotContainsString('>The error<', $html);
        $this->assertStringContainsString("\nNo error was recorded.\n", $this->textOf($mail));
    }

    // Fails without: only a recorded error masked, for a host's Redactor may rewrite any text whole.
    public function test_the_sentence_for_no_error_is_not_given_to_the_redactor(): void
    {
        config(['plexus.redact_steps' => true]);
        $this->app->instance(Redactor::class, new class implements Redactor
        {
            public function redact(string $text): string
            {
                return 'withheld';
            }
        });

        $html = $this->mailOf($this->withError($this->aStepFails(), null))->render();

        $this->assertStringContainsString('>No error was recorded.<', $html);
    }

    // Fails without: the error masked where plexus.redact_steps is on.
    public function test_the_error_is_masked_where_steps_are_redacted_and_whole_where_not(): void
    {
        $run = $this->withError($this->aStepFails(), 'No mail to ada@example.com.');

        $this->assertStringContainsString('>No mail to ada@example.com.<', $this->mailOf($run)->render());

        config(['plexus.redact_steps' => true]);
        $this->assertStringContainsString('>No mail to [e-mail].<', $this->mailOf($run)->render());
    }

    // Fails without: Masked in place of the bound Redactor alone.
    public function test_a_redactor_that_throws_leaves_the_patterns_to_mask(): void
    {
        config(['plexus.redact_steps' => true]);
        $this->app->instance(Redactor::class, new class implements Redactor
        {
            public function redact(string $text): string
            {
                throw new \RuntimeException('no redactor');
            }
        });
        $run = $this->withError($this->aStepFails(), 'No mail to ada@example.com.');

        $this->assertStringContainsString('>No mail to [e-mail].<', $this->mailOf($run)->render());
    }

    // Fails without: no block at all where neither the Redactor nor the patterns could mask the error.
    public function test_an_error_that_could_not_be_masked_is_left_out(): void
    {
        $run = $this->withError($this->aStepFails(), 'No mail to ada@example.com.');
        config(['plexus.redact_steps' => true]);
        $this->app->instance(Redactor::class, new class implements Redactor
        {
            public function redact(string $text): string
            {
                // Leaves PCRE unable to run the patterns that stand in for this one.
                ini_set('pcre.backtrack_limit', '1');

                throw new \RuntimeException('no redactor');
            }
        });
        $mail = $this->mailOf($run);

        try {
            $mail->build();
        } finally {
            ini_restore('pcre.backtrack_limit');
        }
        $html = View::make('plexus::failed', $mail->viewData)->render();

        foreach (['No mail to', 'The error', 'No error was recorded.'] as $part) {
            $this->assertStringNotContainsString($part, $html);
        }
    }

    // Fails without: the mask before the cut, and the cut at 2000 with both numbers.
    public function test_a_long_error_is_masked_and_then_cut_at_2000(): void
    {
        config(['plexus.redact_steps' => true]);
        $error = str_repeat('a', 1989).' ada@example.com ';
        $run = $this->withError($this->aStepFails(), $error.str_repeat('b', 6412 - mb_strlen($error)));
        $mail = $this->mailOf($run);

        $html = $mail->render();

        $this->assertStringContainsString(' [e-mail] b', $mail->viewData['error']);
        $this->assertSame(2000, mb_strlen($mail->viewData['error']));
        $this->assertStringContainsString(
            '>The mail shows the first 2,000 of 6,405 characters. The whole text is on the run\'s page.<',
            $html,
        );
    }

    // Fails without: the note in place of the button, and no go-on sentence with the dashboard off.
    public function test_with_the_dashboard_off_the_mail_names_the_run_and_the_flow_and_gives_no_link(): void
    {
        Route::setRoutes(new RouteCollection);
        $run = $this->aStepFails();
        $mail = $this->mailOf($run);
        $note = "This application's Plexus dashboard is off, so this mail has no link. "
            ."Run {$run->getKey()} of flow {$run->flow->slug}.";

        $html = $mail->render();

        $this->assertStringContainsString('>'.$note.'<', $html);
        foreach (['href=', 'Open run', 'sends the run on'] as $part) {
            $this->assertStringNotContainsString($part, $html);
        }
        $this->assertStringContainsString("\n{$note}\n", $this->textOf($mail));
    }

    // Fails without: `{{ }}` in the HTML view and `{!! !!}` in the text view.
    public function test_what_the_run_wrote_is_escaped_in_the_html_and_as_written_in_the_text(): void
    {
        $run = $this->withError($this->aStepFails(), '<b>Tom & Jerry</b>');
        $run->flow->update(['name' => "Editor's <News>"]);
        $mail = $this->mailOf($run);

        $html = $mail->render();
        $text = $this->textOf($mail);

        $this->assertStringNotContainsString('<b>Tom', $html);
        $this->assertStringNotContainsString('<News>', $html);
        $this->assertStringContainsString(e('<b>Tom & Jerry</b>'), $html);
        $this->assertStringContainsString("A run of Editor's <News> failed", $text);
        $this->assertStringContainsString("\n<b>Tom & Jerry</b>\n", $text);
    }

    // Fails without: a variable a host's view reads, under its name.
    public function test_a_hosts_view_that_reads_the_variables_renders(): void
    {
        $run = $this->aStepFails();
        View::prependNamespace('plexus', __DIR__.'/../fixtures/views/host');

        $html = $this->mailOf($run)->render();

        $said = "Run {$run->getKey()} of {$run->flow->name} ({$run->flow->slug}) failed";
        $this->assertStringContainsString($said, $html);
        $this->assertStringContainsString('Step: send', $html);
        $this->assertStringContainsString('It can go on.', $html);
        $this->assertStringContainsString('http://localhost/plexus/runs/'.$run->getKey(), $html);
    }
}
