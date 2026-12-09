<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Facades\Plexus;
use NeuroMomentum\Plexus\Tests\TestCase;

class ActorTest extends TestCase
{
    private function requestOf(?array $user): Request
    {
        $request = Request::create('/');
        $request->setUserResolver(fn () => $user === null ? null : new GenericUser($user));

        return $request;
    }

    public function test_the_hosts_resolver_is_asked_with_the_request(): void
    {
        $request = $this->requestOf(['id' => 1, 'email' => 'a@example.test']);
        $given = null;
        Plexus::actor(function (Request $asked) use (&$given) {
            $given = $asked;

            return 'ops-team';
        });

        $this->assertSame('ops-team', Actor::of($request));
        $this->assertSame($request, $given);
    }

    public function test_without_a_resolver_the_users_email_comes_first(): void
    {
        $this->assertSame('a@example.test', Actor::of($this->requestOf(['id' => 7, 'email' => 'a@example.test', 'name' => 'Ann'])));
    }

    public function test_then_its_name(): void
    {
        $this->assertSame('Ann', Actor::of($this->requestOf(['id' => 7, 'email' => '', 'name' => 'Ann'])));
        $this->assertSame('Ann', Actor::of($this->requestOf(['id' => 7, 'name' => 'Ann'])));
    }

    public function test_then_its_key_as_a_string(): void
    {
        $this->assertSame('7', Actor::of($this->requestOf(['id' => 7])));
        $this->assertSame('7', Actor::of($this->requestOf(['id' => 7, 'email' => ['not', 'a string'], 'name' => ''])));
    }

    public function test_a_user_with_nothing_to_name_it_by_is_nobody(): void
    {
        $this->assertNull(Actor::of($this->requestOf(['id' => null])));
        $this->assertNull(Actor::of($this->requestOf(['id' => ''])));
    }

    public function test_a_key_of_nought_is_a_name_when_the_user_has_no_other(): void
    {
        $this->assertSame('0', Actor::of($this->requestOf(['id' => 0])));
        $this->assertSame('0', Actor::of($this->requestOf(['id' => 0, 'email' => null, 'name' => null])));
    }

    public function test_no_user_is_nobody(): void
    {
        $this->assertNull(Actor::of($this->requestOf(null)));
    }

    public function test_an_answer_of_the_resolver_that_is_not_a_non_empty_string_is_nobody_and_the_user_is_not_asked(): void
    {
        $request = $this->requestOf(['id' => 1, 'email' => 'a@example.test']);

        foreach (['', 5, null, ['x'], true] as $answer) {
            Plexus::actor(fn (Request $asked) => $answer);

            $this->assertNull(Actor::of($request), var_export($answer, true));
        }
    }

    public function test_the_last_resolver_given_is_the_one_asked(): void
    {
        Plexus::actor(fn () => 'first');
        Plexus::actor(fn () => 'second');

        $this->assertSame('second', Actor::of($this->requestOf(null)));
    }

    public function test_a_name_longer_than_the_column_is_cut_not_refused(): void
    {
        $this->assertSame(str_repeat('é', 255), Actor::of($this->requestOf(['id' => 1, 'email' => str_repeat('é', 300)])));

        Plexus::actor(fn () => str_repeat('x', 256));
        $this->assertSame(str_repeat('x', 255), Actor::of($this->requestOf(null)));
    }

    public function test_a_name_is_trimmed_and_one_of_only_blanks_is_nobody(): void
    {
        Plexus::actor(fn () => "  ada@example.com\t");
        $this->assertSame('ada@example.com', Actor::of($this->requestOf(null)));

        Plexus::actor(fn () => "   \n");
        $this->assertNull(Actor::of($this->requestOf(null)));

        Plexus::actor(fn () => ' '.str_repeat('x', 300));
        $this->assertSame(str_repeat('x', 255), Actor::of($this->requestOf(null)), 'Trimmed, then cut.');
    }

    public function test_a_name_of_exactly_the_column_is_kept_whole(): void
    {
        $this->assertSame(str_repeat('a', 255), Actor::of($this->requestOf(['id' => 1, 'email' => str_repeat('a', 255)])));
    }
}
