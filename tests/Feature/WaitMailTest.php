<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use NeuroMomentum\Plexus\Events\RunWaiting;
use NeuroMomentum\Plexus\Mail\WaitMail;
use NeuroMomentum\Plexus\Models\Option;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Plexus;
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

    // Fails without: the mail a wait for a person sends to each address, with its question, text, limit and link.
    public function test_a_wait_for_a_person_is_mailed_to_the_addresses_of_waits_to()
    {
        $this->freezeSecond();
        Mail::fake();
        config(['plexus.waits.to' => 'editor@example.com, chief@example.com']);

        $run = $this->newsRun();

        $this->assertSame('waiting', $run->status);
        Mail::assertSent(WaitMail::class, 1);
        Mail::assertSent(WaitMail::class, function (WaitMail $mail) use ($run) {
            $text = $mail->render();

            return $mail->hasTo('editor@example.com') && $mail->hasTo('chief@example.com')
                && $mail->subject === 'A run of News waits for your answer'
                && str_contains($text, 'Publish this?') && str_contains($text, 'Draft one.')
                && str_contains($text, now()->addDays(3)->setTimezone(config('app.timezone'))->format('Y-m-d H:i T'))
                && str_contains($text, 'http://localhost/plexus/runs/'.$run->getKey());
        });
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

        Mail::assertSent(WaitMail::class, function (WaitMail $mail) use ($run) {
            $text = $mail->render();

            return str_contains($text, (string) $run->getKey()) && str_contains($text, 'news') && ! str_contains($text, 'http');
        });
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

    // Fails without: the view's escaping of what a run wrote.
    public function test_the_mail_escapes_what_the_run_wrote()
    {
        Mail::fake();
        config(['plexus.waits.to' => 'editor@example.com']);

        $this->newsRun('<b>Hi</b>');

        Mail::assertSent(WaitMail::class, function (WaitMail $mail) {
            $html = $mail->render();

            return str_contains($html, '&lt;b&gt;Hi&lt;/b&gt;') && ! str_contains($html, '<b>Hi</b>');
        });
    }
}
