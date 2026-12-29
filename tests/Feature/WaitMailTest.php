<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use NeuroMomentum\Plexus\Events\RunWaiting;
use NeuroMomentum\Plexus\Mail\Pages;
use NeuroMomentum\Plexus\Mail\WaitMail;
use NeuroMomentum\Plexus\Models\Option;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\HaltedRuns;
use NeuroMomentum\Plexus\Tests\Support\ApprovalFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A run that starts to wait for a person is mailed to the addresses of waits.to, and a mail never touches the run. */
class WaitMailTest extends TestCase
{
    use ApprovalFlow;
    use RefreshDatabase;

    private function newsRun(string $draft = 'Draft one.'): Run
    {
        $this->fake($this->drafted($draft));
        $this->news();

        return $this->app->make(Plexus::class)->run('news', ['text' => 'Hi']);
    }

    /** @param array<string, mixed> $wait attributes set on the run's wait in memory */
    private function mailOf(Run $run, array $wait = []): WaitMail
    {
        $found = $this->waitOf($run);
        foreach ($wait as $key => $value) {
            $found->{$key} = $value;
        }

        return new WaitMail($run, $found);
    }

    // Fails without: the mail a wait for a person sends to each address, with its question, text, limit and link.
    public function test_a_wait_for_a_person_is_mailed_to_the_addresses_of_waits_to()
    {
        $this->freezeSecond();
        Mail::fake();
        config(['plexus.waits.to' => 'editor@example.com, chief@example.com']);

        $run = $this->newsRun();

        $this->assertSame('waiting', $run->status);
        Mail::assertSent(WaitMail::class, 1);
        $mail = Mail::sent(WaitMail::class)->first();
        $html = $mail->render();
        $due = now()->addDays(3)->setTimezone(config('app.timezone'));
        $address = 'http://localhost/plexus/runs/'.$run->getKey();

        $this->assertTrue($mail->hasTo('editor@example.com') && $mail->hasTo('chief@example.com'));
        $this->assertSame('Approval needed: News, answer by '.$due->format('j M H:i T'), $mail->subject);
        foreach ([
            '>Approval needed<',
            '>A run of News waits for your answer<',
            '>Flow<',
            '>Answer by<',
            '>Run<',
            '>Question<',
            '>What you are asked to read<',
            '>Read the text below, then answer on the run\'s page.<',
            'Publish this?',
            'Draft one.',
            $due->format('Y-m-d H:i T'),
            '>Or open this address:<',
            '>'.$address.'<',
            '>Nothing in this mail answers the run. You answer Yes or No on its page.<',
            '>You get this mail because your address is among those asked to answer waiting runs.<',
        ] as $part) {
            $this->assertStringContainsString($part, $html);
        }
        $this->assertMatchesRegularExpression('#<a href="'.preg_quote($address, '#').'"[^>]*>Open run '.$run->getKey().'</a>#', $html);
    }

    // Fails without: RunWaiting raised for a stopped run that waits again
    public function test_an_approval_asked_again_is_mailed_again()
    {
        Mail::fake();
        config(['plexus.waits.to' => 'editor@example.com']);
        $run = $this->newsRun();
        $this->app->make(Plexus::class)->stop($run, 'bob');

        $this->app->make(HaltedRuns::class)->goOn($run->fresh(), 'bob');

        Mail::assertSent(WaitMail::class, 2);
    }

    // Fails without: the format `j M H:i T` in the application's zone.
    public function test_the_subject_gives_the_time_limit_in_the_applications_zone_with_a_day_of_one_digit()
    {
        config(['app.timezone' => 'Europe/Vilnius']);
        $mail = $this->mailOf($this->newsRun(), ['due_at' => Carbon::parse('2027-01-07 07:05:00', 'UTC')]);

        $html = $mail->render();

        $this->assertSame('Approval needed: News, answer by 7 Jan 09:05 EET', $mail->subject);
        $this->assertStringContainsString('2027-01-07 09:05 EET', $html);
    }

    // Fails without: the second form of the subject.
    public function test_a_wait_with_no_time_limit_names_the_flow_alone_and_has_no_answer_by()
    {
        $mail = $this->mailOf($this->newsRun(), ['due_at' => null]);

        $html = $mail->render();

        $this->assertSame('Approval needed: News', $mail->subject);
        $this->assertStringNotContainsString('Answer by', $html);
    }

    // Fails without: the row left out in the first round.
    public function test_the_round_is_a_fact_only_after_the_first_round()
    {
        $run = $this->newsRun();

        $this->assertStringNotContainsString('Round', $this->mailOf($run)->render());
        $this->assertMatchesRegularExpression('#>Round</td>\s*<td[^>]*>2</td>#', $this->mailOf($run, ['round' => 2])->render());
    }

    // Fails without: the limit of 20000 in place of 2000.
    public function test_a_text_under_the_limit_is_whole_and_has_no_cut()
    {
        $draft = str_repeat('a', 5996).'TAIL';
        $mail = $this->mailOf($this->newsRun($draft));

        $html = $mail->render();

        $this->assertStringContainsString($draft, $html);
        $this->assertNull($mail->viewData['cut']);
        $this->assertStringNotContainsString('The mail shows the first', $html);
    }

    // Fails without: the cut with nothing put inside and the sentence outside the block.
    public function test_a_text_over_the_limit_is_cut_at_it_and_the_numbers_stand_under_the_block()
    {
        $mail = $this->mailOf($this->newsRun(str_repeat('a', 20000).'TAIL'));

        $html = $mail->render();

        $this->assertSame(str_repeat('a', 20000), $mail->viewData['shown']);
        $this->assertSame(['shown' => 20000, 'of' => 20004], $mail->viewData['cut']);
        $this->assertStringContainsString('>'.str_repeat('a', 20000).'<', $html);
        $this->assertStringNotContainsString('TAIL', $html);
        $this->assertStringNotContainsString('[cut:', $html);
        $this->assertStringContainsString('>The mail shows the first 20,000 of 20,004 characters. The whole text is on the run\'s page.<', $html);
    }

    // Fails without: `Options::shownCharacters()` read by the mail, or a cut by bytes.
    public function test_the_limit_set_on_the_settings_page_is_used_and_counts_characters()
    {
        Option::create(['key' => 'waits.shown_characters', 'value' => 10, 'actor' => 'ada@example.com', 'via' => 'dashboard']);

        $whole = $this->mailOf($this->newsRun(str_repeat('ž', 10)));
        $whole->render();
        $this->assertNull($whole->viewData['cut']);

        $cut = $this->mailOf($this->newsRun(str_repeat('ž', 11)));
        $html = $cut->render();
        $this->assertSame(str_repeat('ž', 10), $cut->viewData['shown']);
        $this->assertSame(['shown' => 10, 'of' => 11], $cut->viewData['cut']);
        $this->assertStringContainsString('The mail shows the first 10 of 11 characters.', $html);
    }

    // Fails without: the default for a `waits` array with no key.
    public function test_a_config_published_before_the_update_gives_20000_characters()
    {
        config(['plexus.waits' => ['to' => 'editor@example.com']]);
        $mail = $this->mailOf($this->newsRun(str_repeat('a', 20001)));

        $mail->render();

        $this->assertSame(['shown' => 20000, 'of' => 20001], $mail->viewData['cut']);
    }

    // Fails without: `$message->embed(Mark::PNG)` in the layout the view is wrapped in.
    public function test_a_sent_mail_embeds_the_mark_and_says_plexus_as_text()
    {
        config(['mail.default' => 'array', 'plexus.waits.to' => 'editor@example.com']);

        $this->newsRun();

        $messages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages->first()->getOriginalMessage();
        $this->assertStringContainsString('src="cid:', $email->getHtmlBody());
        $this->assertStringContainsString('>Plexus<', $email->getHtmlBody());
        $this->assertCount(1, $email->getAttachments());
        $mark = $email->getAttachments()[0];
        $this->assertSame(['inline', 'image', 'png'], [$mark->getDisposition(), $mark->getMediaType(), $mark->getMediaSubtype()]);
    }

    // Fails without: the layout as a component, since a section belongs to every view until the outermost one ends.
    public function test_a_mail_rendered_inside_a_hosts_view_keeps_its_own_text_and_leaves_the_pages(): void
    {
        $run = $this->newsRun();
        // In an array, since a view renders a Renderable given to it at once, outside itself.
        $mails = [$this->mailOf($run, ['shown' => 'The first text.']), $this->mailOf($run, ['shown' => 'The second text.'])];
        $held = new \ArrayObject;

        $after = Blade::render(<<<'BLADE'
            @section('content', 'What the page holds.')
            @php($held->append($mails[0]->render()))
            @yield('content')
            BLADE, compact('mails', 'held'), deleteCachedView: true);
        $around = Blade::render(<<<'BLADE'
            @section('content')
            What the page holds.
            @php($held->append($mails[0]->render()))
            @php($held->append($mails[1]->render()))
            @endsection
            @yield('content')
            BLADE, compact('mails', 'held'), deleteCachedView: true);

        $this->assertSame(['under a section: own', 'first of two: own', 'second of two: own', 'the pages: What the page holds. / What the page holds.'], [
            'under a section: '.(str_contains($held[0], '>The first text.<') ? 'own' : 'another'),
            'first of two: '.(str_contains($held[1], '>The first text.<') ? 'own' : 'another'),
            'second of two: '.(str_contains($held[2], '>The second text.<') ? 'own' : 'another'),
            'the pages: '.trim($after).' / '.trim($around),
        ]);
    }

    private function sentTextOf(?WaitMail $mail = null): string
    {
        if ($mail !== null) {
            Mail::mailer('array')->to('editor@example.com')->send($mail);
        }

        return (string) Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getTextBody();
    }

    // Fails without: `->text('plexus::waiting_text')`.
    public function test_the_mail_has_a_plain_text_part_with_the_question_the_text_and_the_address()
    {
        $this->freezeSecond();
        config(['mail.default' => 'array', 'plexus.waits.to' => 'editor@example.com']);

        $run = $this->newsRun();

        $this->assertSame(implode("\n", [
            'A run of News waits for your answer',
            '',
            "Read the text below, then answer on the run's page.",
            '',
            'Flow: News',
            'Answer by: '.now()->addDays(3)->setTimezone(config('app.timezone'))->format('Y-m-d H:i T'),
            'Run: '.$run->getKey(),
            '',
            'Question',
            'Publish this?',
            '',
            'What you are asked to read',
            'Draft one.',
            '',
            'http://localhost/plexus/runs/'.$run->getKey(),
            '',
            'Nothing in this mail answers the run. You answer Yes or No on its page.',
            '',
            'Sent by Plexus in '.config('app.name').'.',
            'You get this mail because your address is among those asked to answer waiting runs.',
        ]), rtrim($this->sentTextOf(), "\n"));
    }

    // Fails without: the cut sentence in the text view.
    public function test_the_plain_text_part_of_a_cut_text_says_how_much_is_shown()
    {
        config(['plexus.waits.shown_characters' => 10]);

        $text = $this->sentTextOf($this->mailOf($this->newsRun('abcdefghijTAIL')));

        $this->assertStringContainsString("\nabcdefghij\n\nThe mail shows the first 10 of 14 characters. The whole text is on the run's page.\n\n", $text);
        $this->assertStringNotContainsString('TAIL', $text);
    }

    // Fails without: the note in the text view.
    public function test_the_plain_text_part_with_the_dashboard_off_has_the_note_and_no_address()
    {
        Route::setRoutes(new RouteCollection);
        config(['plexus.waits.shown_characters' => 10]);
        $run = $this->newsRun('abcdefghijTAIL');

        $text = $this->sentTextOf($this->mailOf($run, ['due_at' => null, 'round' => 2]));

        $this->assertStringContainsString("answer\n\nFlow: News\nRound: 2\nRun: ", $text);
        $this->assertStringContainsString("characters.\n\nThis application's Plexus dashboard is off, so this mail has no link. Run {$run->getKey()} of flow news.\n\nSent by", $text);
        foreach (['http', 'Read the text below', 'Nothing in this mail', 'The whole text'] as $part) {
            $this->assertStringNotContainsString($part, $text);
        }
    }

    // Fails without: `{!! !!}` in the text view.
    public function test_the_plain_text_part_holds_what_the_run_wrote_as_written()
    {
        config(['mail.default' => 'array', 'plexus.waits.to' => 'editor@example.com', 'app.name' => 'Acme & Sons']);
        $this->fake($this->drafted('<b>Hi</b>'));
        $this->news(['question' => "Publish Tom & Jerry's item?"])->flow->update(['name' => "Editor's News & Co"]);

        $this->app->make(Plexus::class)->run('news', ['text' => 'Hi']);

        $text = $this->sentTextOf();
        foreach (['<b>Hi</b>', "\nPublish Tom & Jerry's item?\n", "\nFlow: Editor's News & Co\n", "A run of Editor's News & Co waits", 'Sent by Plexus in Acme & Sons.'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
    }

    // Fails without: `trim()` where the mail decides there is no text.
    public function test_a_text_of_only_white_space_is_no_text()
    {
        $mail = $this->mailOf($this->newsRun(), ['shown' => " \n\t "]);

        $html = $mail->render();

        $this->assertNull($mail->viewData['shown']);
        $this->assertStringNotContainsString('What you are asked to read', $html);
    }

    // Fails without: the lead left out where there is no text to read.
    public function test_a_mail_with_no_text_asks_nobody_to_read_one_and_still_links_to_the_run()
    {
        config(['mail.default' => 'array']);
        $run = $this->newsRun();
        $address = 'http://localhost/plexus/runs/'.$run->getKey();

        foreach ([null, '', " \n\t "] as $shown) {
            $mail = $this->mailOf($run, ['shown' => $shown]);
            $html = $mail->render();
            $text = $this->sentTextOf($mail);

            $this->assertStringNotContainsString('Read the text below', $html);
            $this->assertStringNotContainsString('Read the text below', $text);
            $this->assertStringContainsString('href="'.$address.'"', $html);
            $this->assertStringContainsString("\n{$address}\n", $text);
        }
    }

    // Fails without: a variable a host's view reads today, under its name.
    public function test_a_hosts_view_written_for_todays_variables_still_renders()
    {
        $run = $this->newsRun();
        View::prependNamespace('plexus', __DIR__.'/../fixtures/views/host');
        $mail = $this->mailOf($run, ['round' => 2]);

        $html = $mail->render();

        foreach ([
            'A run of news waits for your answer.',
            'This is round 2.',
            'Question: Publish this?',
            'Draft one.',
            'Answer by: '.$mail->viewData['due'],
            'Run: '.$run->getKey(),
            'http://localhost/plexus/runs/'.$run->getKey(),
        ] as $part) {
            $this->assertStringContainsString($part, $html);
        }
    }

    // Fails without: no fallback to digest.to or to an absent key, and only a person's wait mailed.
    public function test_no_address_mails_nobody_and_a_delay_is_never_mailed()
    {
        Mail::fake();
        config(['plexus.digest.to' => 'digest@example.com']);

        foreach ([null, '', ' , '] as $value) {
            config(['plexus.waits.to' => $value]);
            $this->newsRun();
        }
        // A key that is not there is no address either.
        $without = config('plexus');
        unset($without['waits']);
        config(['plexus' => $without]);
        $this->assertNull(config('plexus.waits'));
        $this->newsRun();
        Mail::assertNothingSent();

        config(['plexus.waits.to' => 'editor@example.com']);
        $this->later();
        $this->assertSame('waiting', $this->app->make(Plexus::class)->run('later', [])->status);
        Mail::assertNothingSent();
    }

    // Fails without: a link only where the dashboard has a route, so a host with the dashboard off gets none.
    public function test_with_the_dashboard_off_the_mail_names_the_run_and_the_flow_and_gives_no_link()
    {
        Mail::fake();
        config(['plexus.waits.to' => 'editor@example.com']);
        Route::setRoutes(new RouteCollection);
        $this->assertFalse(Route::has('plexus.shell'));

        $run = $this->newsRun();

        $html = Mail::sent(WaitMail::class)->first()->render();

        $this->assertStringContainsString('>This application\'s Plexus dashboard is off, so this mail has no link. Run '.$run->getKey().' of flow news.<', $html);
        foreach (['href=', 'Open run', 'Or open this address:', 'Nothing in this mail answers the run.', 'Read the text below'] as $part) {
            $this->assertStringNotContainsString($part, $html);
        }

        config(['plexus.waits.shown_characters' => 10]);
        $cut = $this->mailOf($run, ['shown' => str_repeat('a', 14)])->render();

        $this->assertStringContainsString('>The mail shows the first 10 of 14 characters.<', $cut);
        $this->assertStringNotContainsString('The whole text is on the run\'s page.', $cut);
    }

    // Fails without: the catch around the whole listener, so a mail that fails neither fails nor stops a run.
    public function test_a_mail_that_cannot_be_sent_is_reported_and_the_run_still_waits()
    {
        Exceptions::fake();
        config(['plexus.waits.to' => 'editor@example.com']);
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));
        $hostHeard = 0;
        Event::listen(RunWaiting::class, function () use (&$hostHeard) {
            $hostHeard++;
        });

        $run = $this->newsRun();

        $this->assertSame('waiting', $run->fresh()->status);
        $this->assertNull($this->waitOf($run)->answer);
        Exceptions::assertReported(fn (\RuntimeException $error) => $error->getMessage() === 'smtp down');
        $this->assertSame(1, $hostHeard);
    }

    // Fails without: the guarded report of a mail that fails, which inside a host's transaction would throw at the host's commit.
    public function test_a_reporter_that_throws_leaves_a_wait_whose_mail_fails_waiting()
    {
        config(['plexus.waits.to' => 'editor@example.com']);
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('smtp down'));
        $this->app->make(ExceptionHandler::class)->reportable(fn (\Throwable $error) => throw new \LogicException('The log is full.'));

        $run = DB::connection(config('plexus.connection'))->transaction(fn () => $this->newsRun());

        $this->assertSame('waiting', $run->fresh()->status);
        $this->assertNull($this->waitOf($run)->answer);
    }

    // Fails without: Options::addresses('waits.to') in the listener, as config() alone would read.
    public function test_the_value_set_on_the_settings_page_is_used()
    {
        Mail::fake();
        config(['plexus.waits.to' => 'editor@example.com']);
        Option::create(['key' => 'waits.to', 'value' => 'ops@example.com', 'actor' => 'ada@example.com', 'via' => 'dashboard']);

        $this->newsRun();

        Mail::assertSent(WaitMail::class, fn (WaitMail $mail) => $mail->hasTo('ops@example.com') && ! $mail->hasTo('editor@example.com'));
    }

    // Fails without: an address of a flow's failed runs, and none for either page with the dashboard off.
    public function test_the_pages_a_mail_links_to_are_named_and_there_are_none_with_the_dashboard_off(): void
    {
        $this->assertStringEndsWith('runs?flow=morning-news&status=failed', Pages::failedRuns('morning-news'));

        Route::setRoutes(new RouteCollection);

        $this->assertSame([null, null], [Pages::run(7), Pages::failedRuns('morning-news')]);
    }

    // Fails without: the view's escaping of what a run wrote and of the application's name.
    public function test_the_mail_escapes_what_the_run_wrote()
    {
        Mail::fake();
        config(['plexus.waits.to' => 'editor@example.com', 'app.name' => 'Acme & Sons']);

        $this->newsRun('<b>Hi</b>');

        Mail::assertSent(WaitMail::class, function (WaitMail $mail) {
            $html = $mail->render();

            return str_contains($html, '&lt;b&gt;Hi&lt;/b&gt;') && ! str_contains($html, '<b>Hi</b>')
                && str_contains($html, 'Sent by Plexus in Acme &amp; Sons.');
        });
    }
}
