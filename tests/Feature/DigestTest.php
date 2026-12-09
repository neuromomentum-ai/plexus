<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\FailingTransport;
use NeuroMomentum\Plexus\Tests\TestCase;
use Symfony\Component\Mailer\SentMessage;

class DigestTest extends TestCase
{
    use RefreshDatabase;

    private Version $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        config([
            'mail.default' => 'array',
            'plexus.digest.to' => 'owner@example.com',
            'plexus.digest.per_mail' => 200,
            'plexus.digest.mails' => 5,
        ]);
    }

    /** A run as the interpreter leaves it; $model is what its one step recorded (null: no model was called). */
    private function ran(array $attributes = [], ?string $model = 'm1', ?Version $version = null): Run
    {
        $version ??= $this->version;
        static $minute = 0;
        $started = now()->subDays(2)->addMinutes(++$minute);

        $run = Run::create($attributes + [
            'flow_id' => $version->flow_id,
            'version_id' => $version->getKey(),
            'triggered_by' => 'chat',
            'status' => 'done',
            'input' => ['text' => 'What do you build?'],
            'output' => ['text' => 'Agent flows.', 'fixed' => false],
            'cost_usd' => 0.0012,
            'started_at' => $started,
        ]);
        $run->steps()->create(['sequence' => 1, 'node_id' => 'agent', 'type' => 'agent', 'model' => $model, 'started_at' => $started]);

        return $run;
    }

    private function sent(): array
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()->all();
    }

    private function body(int $index = 0): string
    {
        return $this->sent()[$index]->getOriginalMessage()->getHtmlBody();
    }

    public function test_it_mails_a_waiting_run_and_marks_it()
    {
        $run = $this->ran();

        $this->artisan('plexus:digest')->assertExitCode(0);

        $this->assertCount(1, $this->sent());
        $message = $this->sent()[0]->getOriginalMessage();
        $this->assertSame('Plexus digest: 1 exchange', $message->getSubject());
        $this->assertSame('owner@example.com', $message->getTo()[0]->getAddress());
        $this->assertStringContainsString('What do you build?', $this->body());
        $this->assertStringContainsString('Agent flows.', $this->body());
        $this->assertStringContainsString('0.001200 USD', $this->body());
        $this->assertNotNull($run->fresh()->digested_at);
    }

    public function test_a_run_already_mailed_is_not_mailed_again()
    {
        $this->ran();

        $this->artisan('plexus:digest')->assertExitCode(0);
        $this->artisan('plexus:digest')->expectsOutput('Nothing is waiting for the digest.')->assertExitCode(0);

        $this->assertCount(1, $this->sent());
    }

    public function test_a_run_an_evaluation_played_is_never_mailed()
    {
        $run = $this->ran(['triggered_by' => 'evaluation']);

        $this->artisan('plexus:digest')->assertExitCode(0);

        $this->assertCount(0, $this->sent());
        $this->assertNull($run->fresh()->digested_at);
    }

    public function test_a_run_that_is_not_done_is_never_mailed()
    {
        $this->ran(['status' => 'failed', 'output' => null]);
        $this->ran(['status' => 'running', 'output' => null]);

        $this->artisan('plexus:digest')->assertExitCode(0);

        $this->assertCount(0, $this->sent());
    }

    public function test_a_run_with_no_step_that_called_a_model_is_never_mailed()
    {
        $this->ran(model: null);

        $this->artisan('plexus:digest')->assertExitCode(0);

        $this->assertCount(0, $this->sent());
    }

    public function test_runs_are_batched_into_mails_oldest_first()
    {
        config(['plexus.digest.per_mail' => 2]);
        $runs = [];
        foreach (range(1, 5) as $number) {
            $runs[] = $this->ran(['input' => ['text' => "question {$number}"]]);
        }

        $this->artisan('plexus:digest')->assertExitCode(0);

        $this->assertCount(3, $this->sent());
        $this->assertSame('Plexus digest: 2 exchanges (1 of 3)', $this->sent()[0]->getOriginalMessage()->getSubject());
        $this->assertSame('Plexus digest: 1 exchange (3 of 3)', $this->sent()[2]->getOriginalMessage()->getSubject());
        $this->assertStringContainsString('question 1', $this->body(0));
        $this->assertStringContainsString('question 2', $this->body(0));
        $this->assertStringContainsString('question 3', $this->body(1));
        $this->assertStringContainsString('question 5', $this->body(2));
        $this->assertSame(0, Run::query()->whereNull('digested_at')->count());
    }

    public function test_more_waiting_than_the_cap_mails_the_oldest_names_the_rest_and_succeeds()
    {
        config(['plexus.digest.per_mail' => 2, 'plexus.digest.mails' => 2]);
        $runs = [];
        foreach (range(1, 6) as $number) {
            $runs[] = $this->ran(['input' => ['text' => "question {$number}"]]);
        }

        $this->artisan('plexus:digest')
            ->expectsOutputToContain('2 run(s) are still waiting')
            ->assertExitCode(0);

        $this->assertCount(2, $this->sent());
        $this->assertNotNull($runs[3]->fresh()->digested_at);
        $this->assertNull($runs[4]->fresh()->digested_at);
        $this->assertNull($runs[5]->fresh()->digested_at);
    }

    public function test_a_mailer_that_throws_leaves_its_runs_and_every_later_one_unmarked()
    {
        config(['plexus.digest.per_mail' => 2]);
        $this->app->make('mail.manager')->extend('failing', fn () => new FailingTransport(failOn: 2));
        config(['mail.default' => 'failing', 'mail.mailers.failing' => ['transport' => 'failing']]);
        $runs = [];
        foreach (range(1, 5) as $number) {
            $runs[] = $this->ran();
        }

        $this->artisan('plexus:digest')
            ->expectsOutputToContain('1 of 3 mails were sent')
            ->expectsOutputToContain('3 run(s) are still waiting')
            ->assertExitCode(1);

        $this->assertNotNull($runs[0]->fresh()->digested_at);
        $this->assertNotNull($runs[1]->fresh()->digested_at);
        $this->assertNull($runs[2]->fresh()->digested_at);
        $this->assertNull($runs[3]->fresh()->digested_at);
        $this->assertNull($runs[4]->fresh()->digested_at);
    }

    public function test_dry_run_says_how_many_wait_and_sends_and_marks_nothing()
    {
        config(['plexus.digest.per_mail' => 2]);
        $run = $this->ran();
        $this->ran();
        $this->ran();

        $this->artisan('plexus:digest --dry-run')
            ->expectsOutput('3 run(s) are waiting: 2 mail(s) would go.')
            ->assertExitCode(0);

        $this->assertCount(0, $this->sent());
        $this->assertNull($run->fresh()->digested_at);
    }

    public function test_with_no_recipient_it_says_so_and_fails_in_every_mode()
    {
        config(['plexus.digest.to' => null]);
        $run = $this->ran();

        $this->artisan('plexus:digest')->expectsOutput('No digest recipient is set: set plexus.digest.to (PLEXUS_DIGEST_TO).')->assertExitCode(1);
        $this->artisan('plexus:digest --dry-run')->expectsOutput('No digest recipient is set: set plexus.digest.to (PLEXUS_DIGEST_TO).')->assertExitCode(1);

        $this->assertCount(0, $this->sent());
        $this->assertNull($run->fresh()->digested_at);
    }

    public function test_a_comma_separated_list_of_recipients_is_mailed_all_at_once()
    {
        config(['plexus.digest.to' => 'a@example.com, b@example.com']);
        $this->ran();

        $this->artisan('plexus:digest')->assertExitCode(0);

        $to = array_map(fn ($address) => $address->getAddress(), $this->sent()[0]->getOriginalMessage()->getTo());
        $this->assertSame(['a@example.com', 'b@example.com'], $to);
    }

    public function test_a_limit_below_one_is_a_configuration_error()
    {
        $run = $this->ran();

        foreach (['per_mail', 'mails'] as $key) {
            config(["plexus.digest.{$key}" => 0]);
            $this->artisan('plexus:digest')
                ->expectsOutput('The digest settings per_mail and mails must each be at least 1.')
                ->assertExitCode(1);
            config(["plexus.digest.{$key}" => 5]);
        }

        $this->assertCount(0, $this->sent());
        $this->assertNull($run->fresh()->digested_at);
    }

    public function test_an_unknown_flow_is_one_sentence_and_fails()
    {
        $this->ran();

        $this->artisan('plexus:digest nothing')->expectsOutput('There is no flow called nothing.')->assertExitCode(1);

        $this->assertCount(0, $this->sent());
    }

    public function test_a_flow_limits_what_is_mailed_and_counted()
    {
        $other = $this->app->make(Plexus::class)->import([
            'plexus' => 1,
            'flow' => ['slug' => 'other', 'name' => 'Other'],
            'version' => ['graph' => [
                'schema' => 1,
                'nodes' => [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'end', 'type' => 'output']],
                'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
            ]],
        ]);
        $mine = $this->ran(['input' => ['text' => 'from decide']]);
        $theirs = $this->ran(['input' => ['text' => 'from other']], version: $other);

        $this->artisan('plexus:digest other --dry-run')->expectsOutput('1 run(s) are waiting: 1 mail(s) would go.')->assertExitCode(0);
        $this->artisan('plexus:digest other')->assertExitCode(0);

        $this->assertCount(1, $this->sent());
        $this->assertStringContainsString('from other', $this->body());
        $this->assertStringNotContainsString('from decide', $this->body());
        $this->assertNotNull($theirs->fresh()->digested_at);
        $this->assertNull($mine->fresh()->digested_at);
    }

    public function test_a_long_text_is_cut_with_a_mark()
    {
        $this->ran(['output' => ['text' => str_repeat('a', 2000).'TAIL', 'fixed' => false]]);

        $this->artisan('plexus:digest')->assertExitCode(0);

        $this->assertStringContainsString(str_repeat('a', 2000), $this->body());
        $this->assertStringNotContainsString('TAIL', $this->body());
        $this->assertStringContainsString('[cut: 2000 of 2004 characters shown]', $this->body());
    }

    public function test_a_users_text_arrives_escaped()
    {
        $this->ran(['input' => ['text' => '<script>alert(1)</script>'], 'output' => ['text' => '<b>bold</b>', 'fixed' => false]]);

        $this->artisan('plexus:digest')->assertExitCode(0);

        $this->assertStringNotContainsString('<script>', $this->body());
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $this->body());
        $this->assertStringNotContainsString('<b>bold</b>', $this->body());
    }

    public function test_a_run_without_text_a_fixed_reply_and_no_cost_show_as_they_are()
    {
        $this->ran(['input' => ['other' => 1], 'output' => ['fixed' => true], 'cost_usd' => null]);

        $this->artisan('plexus:digest')->assertExitCode(0);

        $body = $this->body();
        $this->assertStringContainsString('Input: -', $body);
        $this->assertStringContainsString('Output: -', $body);
        $this->assertStringContainsString('Fixed: yes', $body);
        $this->assertStringContainsString('Cost: -', $body);
    }

    public function test_the_time_is_shown_in_the_applications_zone_with_the_zone_named()
    {
        config(['app.timezone' => 'Europe/Vilnius']);
        $this->ran();

        $this->artisan('plexus:digest')->assertExitCode(0);

        $this->assertMatchesRegularExpression('/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} EE[SD]?T/', $this->body());
    }

    public function test_nothing_waiting_says_so_and_sends_nothing()
    {
        $this->artisan('plexus:digest')->expectsOutput('Nothing is waiting for the digest.')->assertExitCode(0);

        $this->assertCount(0, $this->sent());
    }

    public function test_runs_with_the_same_start_go_in_id_order()
    {
        config(['plexus.digest.per_mail' => 1]);
        $now = now()->subDay();
        $first = $this->ran(['started_at' => $now, 'input' => ['text' => 'first one']]);
        $second = $this->ran(['started_at' => $now, 'input' => ['text' => 'second one']]);

        $this->artisan('plexus:digest')->assertExitCode(0);

        $this->assertStringContainsString('first one', $this->body(0));
        $this->assertStringContainsString('second one', $this->body(1));
    }

    public function test_a_text_of_multi_byte_characters_is_cut_at_characters_not_bytes()
    {
        $this->ran(['output' => ['text' => str_repeat('ž', 2001), 'fixed' => false]]);

        $this->artisan('plexus:digest')->assertExitCode(0);

        $this->assertStringContainsString(str_repeat('ž', 2000).' [cut: 2000 of 2001', $this->body());
    }

    public function test_a_failure_on_the_first_mail_marks_nothing_and_fails()
    {
        $this->app->make('mail.manager')->extend('failing', fn () => new FailingTransport(failOn: 1));
        config(['mail.default' => 'failing', 'mail.mailers.failing' => ['transport' => 'failing']]);
        $run = $this->ran();

        $this->artisan('plexus:digest')
            ->expectsOutputToContain('0 of 1 mails were sent')
            ->expectsOutputToContain('1 run(s) are still waiting')
            ->assertExitCode(1);

        $this->assertNull($run->fresh()->digested_at);
    }

    public function test_the_printed_error_is_its_class_and_first_line_cut_short()
    {
        $this->app->make('mail.manager')->extend('failing', fn () => new class extends FailingTransport
        {
            public function __construct()
            {
                parent::__construct(failOn: 1);
            }

            protected function doSend(SentMessage $message): void
            {
                throw new \RuntimeException(str_repeat('x', 500)."\nsecond line");
            }
        });
        config(['mail.default' => 'failing', 'mail.mailers.failing' => ['transport' => 'failing']]);
        $this->ran();

        $this->artisan('plexus:digest')
            ->expectsOutputToContain('RuntimeException: '.str_repeat('x', 200))
            ->doesntExpectOutputToContain('second line')
            ->doesntExpectOutputToContain(str_repeat('x', 201))
            ->assertExitCode(1);
    }

    public function test_while_another_digest_holds_the_lock_nothing_is_sent_or_marked()
    {
        $run = $this->ran();
        $lock = Cache::lock('plexus:digest', 60);
        $this->assertTrue($lock->get());

        $this->artisan('plexus:digest')->expectsOutput('A digest is already being sent.')->assertExitCode(0);
        $lock->release();

        $this->assertCount(0, $this->sent());
        $this->assertNull($run->fresh()->digested_at);
    }

    public function test_the_lock_is_released_after_a_failed_send()
    {
        $this->app->make('mail.manager')->extend('failing', fn () => new FailingTransport(failOn: 1));
        config(['mail.default' => 'failing', 'mail.mailers.failing' => ['transport' => 'failing']]);
        $this->ran();

        $this->artisan('plexus:digest')->assertExitCode(1);

        $lock = Cache::lock('plexus:digest', 60);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_a_dry_run_needs_no_lock()
    {
        $this->ran();
        $lock = Cache::lock('plexus:digest', 60);
        $lock->get();

        $this->artisan('plexus:digest --dry-run')->expectsOutput('1 run(s) are waiting: 1 mail(s) would go.')->assertExitCode(0);
        $lock->release();
    }

    public function test_a_marking_that_fails_after_the_send_is_said_plainly_and_fails()
    {
        $this->ran();
        DB::listen(function ($query) {
            // SQLite quotes a name with double quotes, MySQL and MariaDB with backticks.
            if (str_starts_with(str_replace('`', '"', $query->sql), 'update "plexus_runs" set "digested_at"')) {
                throw new \RuntimeException('The database went away.');
            }
        });

        $this->artisan('plexus:digest')
            ->expectsOutputToContain('The mail was sent but its runs could not be marked, so they will be mailed again: RuntimeException: The database went away.')
            ->assertExitCode(1);

        $this->assertCount(1, $this->sent());
        // A query listener runs after the statement, so the row itself is marked here; the command's word is the point.
    }

    public function test_a_run_whose_input_is_not_an_array_is_mailed_with_a_dash_marked_and_logged_and_the_rest_are_mailed()
    {
        // Fails without: shown(?array) throws a TypeError on the hand-written string input, the digest dies before marking (here the row is mailed with a dash and marked), and every later run is blocked.
        Log::spy();
        $bad = $this->ran();
        DB::table('plexus_runs')->where('id', $bad->getKey())->update(['input' => json_encode('just a string')]);
        $good = $this->ran(['input' => ['text' => 'a good question']]);

        $this->artisan('plexus:digest')->assertExitCode(0);

        $this->assertCount(1, $this->sent());
        $this->assertStringContainsString('a good question', $this->body());
        $this->assertNotNull($bad->fresh()->digested_at);
        $this->assertNotNull($good->fresh()->digested_at);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_one_exchange_is_said_in_the_singular()
    {
        // Fails without: the subject and the body say "1 exchanges".
        $this->ran();

        $this->artisan('plexus:digest')->assertExitCode(0);

        $this->assertSame('Plexus digest: 1 exchange', $this->sent()[0]->getOriginalMessage()->getSubject());
        $this->assertStringContainsString('1 exchange that a flow', $this->body());
        $this->assertStringNotContainsString('1 exchanges', $this->body());
    }

    public function test_a_run_another_digest_marked_since_the_selection_is_not_mailed_again()
    {
        // Fails without: the selection is read once, so a lock that expired mid-loop lets a second digest mail the later batches too.
        config(['plexus.digest.per_mail' => 2]);
        $runs = [];
        foreach (range(1, 5) as $number) {
            $runs[] = $this->ran(['input' => ['text' => "question {$number}"]]);
        }
        $first = true;
        Event::listen(MessageSent::class, function () use (&$first, $runs) {
            if ($first) {
                $first = false;
                // The other digest, which took the expired lock, mails and marks the second batch.
                Run::query()->whereIn('id', [$runs[2]->getKey(), $runs[3]->getKey()])->update(['digested_at' => now()]);
            }
        });

        $this->artisan('plexus:digest')->assertExitCode(0);

        $this->assertCount(2, $this->sent());
        $this->assertStringContainsString('question 5', $this->body(1));
        $this->assertSame(0, Run::query()->whereNull('digested_at')->count());
    }

    public function test_a_run_is_marked_as_soon_as_it_is_mailed()
    {
        // A failure after the first mail leaves the first run marked.
        config(['plexus.digest.per_mail' => 1]);
        $this->app->make('mail.manager')->extend('failing', fn () => new FailingTransport(failOn: 2));
        config(['mail.default' => 'failing', 'mail.mailers.failing' => ['transport' => 'failing']]);
        $first = $this->ran();
        $second = $this->ran();

        $this->artisan('plexus:digest')->assertExitCode(1);

        $this->assertNotNull($first->fresh()->digested_at);
        $this->assertNull($second->fresh()->digested_at);
    }
}
