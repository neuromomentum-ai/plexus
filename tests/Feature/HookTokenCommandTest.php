<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Hooks\Tokens;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\HookToken;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

class HookTokenCommandTest extends TestCase
{
    use RefreshDatabase;
    use ScheduledFlow;

    private const OFF = 'Hooks are off on this host: no address answers until plexus.hooks.path names a path.';

    private const ASLEEP = 'The hook of decide answers 409 until its active version starts at a webhook trigger.';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);

        if ($this->name() === 'test_with_hooks_on_it_prints_the_address_the_token_is_sent_to') {
            $app['config']->set('plexus.hooks', ['path' => 'hooks']);
        }
    }

    /** One run of the command: its exit code and its lines. */
    private function said(array $arguments): array
    {
        $code = Artisan::call('plexus:hook-token', $arguments);

        return [$code, array_values(array_filter(explode("\n", Artisan::output()), fn (string $line) => $line !== ''))];
    }

    /** The rows of the printed table, each as its cells. */
    private function rows(array $lines): array
    {
        return array_values(array_map(
            fn (string $line) => array_map('trim', explode('|', trim($line, '| '))),
            array_filter($lines, fn (string $line) => str_starts_with($line, '|')),
        ));
    }

    public function test_it_makes_a_token_prints_it_once_and_says_that_no_address_answers_while_hooks_are_off()
    {
        $this->decide();

        [$code, $lines] = $this->said(['flow' => 'decide', 'name' => 'github']);

        $this->assertSame(1, HookToken::count(), 'A token was stored.');
        $row = HookToken::sole();
        $this->assertSame(0, $code);
        $this->assertCount(4, $lines);
        $this->assertSame('Token github of decide, shown only now and stored nowhere in clear:', $lines[0]);
        $this->assertMatchesRegularExpression(Tokens::SHAPE, $lines[1]);
        $this->assertSame(
            [self::OFF, self::ASLEEP],
            array_slice($lines, 2),
        );
        $this->assertSame([hash('sha256', $lines[1]), substr($lines[1], -4), 'console'], [$row->token_hash, $row->last_four, $row->author]);

        // Never again: the list knows its name and its end, and not the token.
        [$code, $listed] = $this->said(['flow' => 'decide']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('github', implode("\n", $listed));
        $this->assertStringContainsString('…'.$row->last_four, implode("\n", $listed));
        $this->assertStringNotContainsString($lines[1], implode("\n", $listed));
        $this->assertStringNotContainsString($row->token_hash, implode("\n", $listed));
    }

    public function test_by_credits_whoever_is_named_and_nobody_is_the_console()
    {
        $this->decide();

        $this->said(['flow' => 'decide', 'name' => 'one', '--by' => '  ada@example.test ']);
        $this->said(['flow' => 'decide', 'name' => 'two', '--by' => '']);
        $this->said(['flow' => 'decide', 'name' => 'three', '--by' => '   ']);

        $this->assertSame(['one' => 'ada@example.test', 'two' => 'console', 'three' => 'console'], HookToken::orderBy('id')->pluck('author', 'name')->all());
    }

    public function test_every_refusal_is_one_line_with_exit_1_and_changes_nothing()
    {
        $this->decide();
        $this->said(['flow' => 'decide', 'name' => 'github']);
        $this->assertSame(1, HookToken::count(), 'A token was stored.');
        $kept = HookToken::sole();

        $refusals = [
            [['flow' => 'nope', 'name' => 'x'], 'There is no flow nope.'],
            [['flow' => 'decide', 'name' => 'a b'], "A token's name must be 1 to 64 letters, digits, - or _."],
            [['flow' => 'decide', 'name' => 'GitHub'], 'The flow decide already has a token named GitHub, whatever the case of its letters.'],
            [['flow' => 'decide', 'name' => 'nobody', '--revoke' => true], 'The flow decide has no token named nobody.'],
            [['flow' => 'decide', '--revoke' => true], 'Name the token to revoke.'],
            [['flow' => 'nope', '--revoke' => true, 'name' => 'x'], 'There is no flow nope.'],
        ];
        foreach ($refusals as [$arguments, $sentence]) {
            [$code, $lines] = $this->said($arguments);
            $this->assertSame([1, [$sentence]], [$code, $lines], $sentence);
            $this->assertDoesNotMatchRegularExpression('/plx_[0-9A-Za-z]{40}/', implode("\n", $lines));
        }

        $this->assertTrue($kept->is(HookToken::sole()), 'Nothing was made and nothing was deleted.');
    }

    public function test_revoke_deletes_the_named_token_of_that_flow_alone()
    {
        $this->decide();
        $other = Flow::create(['slug' => 'other', 'name' => 'Other']);
        $this->said(['flow' => 'decide', 'name' => 'github']);
        $this->said(['flow' => 'other', 'name' => 'github']);

        [$code, $lines] = $this->said(['flow' => 'decide', 'name' => 'github', '--revoke' => true]);

        $this->assertSame([0, ['Revoked the token github of decide.']], [$code, $lines]);
        $this->assertSame([$other->getKey()], HookToken::pluck('flow_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_the_list_shows_names_ends_makers_and_times_and_none_of_the_secret()
    {
        $this->decide();
        $this->travelTo('2026-12-04 18:02:00');
        $this->said(['flow' => 'decide', 'name' => 'github']);
        $this->said(['flow' => 'decide', 'name' => 'stripe', '--by' => 'ada']);
        $this->assertSame(2, HookToken::count(), 'Two tokens were stored.');
        $first = HookToken::query()->where('name', 'github')->sole();
        DB::table('plexus_hook_tokens')->where('id', $first->getKey())->update(['last_used_at' => '2026-12-04 18:40:00']);
        $second = HookToken::query()->where('name', 'stripe')->sole();

        [$code, $lines] = $this->said(['flow' => 'decide']);

        $this->assertSame(0, $code);
        $rows = $this->rows($lines);
        $this->assertSame(['Name', 'Ends in', 'Made by', 'Made', 'Last used'], $rows[0]);
        $this->assertSame(['github', '…'.$first->last_four, 'console', '2026-12-04 18:02 UTC', '2026-12-04 18:40 UTC'], $rows[1]);
        $this->assertSame(['stripe', '…'.$second->last_four, 'ada', '2026-12-04 18:02 UTC', 'never'], $rows[2]);
        $this->assertContains(self::OFF, $lines);

        $this->said(['flow' => 'decide', 'name' => 'github', '--revoke' => true]);
        $this->said(['flow' => 'decide', 'name' => 'stripe', '--revoke' => true]);
        [$code, $lines] = $this->said(['flow' => 'decide']);
        $this->assertSame(0, $code);
        $this->assertSame('decide has no hook tokens.', $lines[0]);
    }

    public function test_the_fault_of_the_path_is_said_and_the_token_is_made_all_the_same()
    {
        $this->decide();
        config(['plexus.hooks' => ['path' => '/hooks']]);

        [$code, $lines] = $this->said(['flow' => 'decide', 'name' => 'github']);

        $this->assertSame(0, $code);
        $this->assertSame(1, HookToken::count());
        $this->assertSame(
            'Hooks are off on this host: plexus.hooks.path must be segments of letters, digits, - or _ with one slash between them, at most 100 characters.',
            $lines[2],
        );
    }

    public function test_a_flow_whose_active_version_starts_at_a_webhook_is_not_told_it_answers_409()
    {
        $this->scheduled([], [], 'trigger.webhook');
        [, $lines] = $this->said(['flow' => 'decide', 'name' => 'github']);
        $this->assertNotContains(self::ASLEEP, $lines);
        $this->assertCount(3, $lines);

        // With no active version it is told.
        $this->flow->update(['active_version_id' => null]);
        [, $lines] = $this->said(['flow' => 'decide', 'name' => 'stripe']);
        $this->assertSame(self::ASLEEP, end($lines));
    }

    public function test_with_hooks_on_it_prints_the_address_the_token_is_sent_to()
    {
        $this->decide();

        [, $lines] = $this->said(['flow' => 'decide', 'name' => 'github']);

        $this->assertSame('Send it as the header "Authorization: Bearer <token>" with POST http://localhost/hooks/decide.', $lines[2]);
        $this->assertStringNotContainsString('Hooks are off', implode("\n", $lines));
    }
}
