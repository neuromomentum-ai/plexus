<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use Illuminate\Support\Facades\Exceptions;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Redaction\Masked;
use NeuroMomentum\Plexus\Tests\TestCase;

class MaskedTest extends TestCase
{
    // Fails without: the bound Redactor asked first
    public function test_a_text_goes_through_the_bound_redactor(): void
    {
        $this->app->make(Plexus::class)->redactUsing(fn (string $text) => str_replace('Ada', '[name]', $text));

        $this->assertSame('[name] wrote', Masked::text('Ada wrote'));
    }

    // Fails without: the PatternRedactor in place of a Redactor that throws, and the fault reported
    public function test_a_redactor_that_throws_leaves_the_text_to_the_pattern_redactor(): void
    {
        Exceptions::fake();
        $this->app->make(Plexus::class)->redactUsing(fn () => throw new \RuntimeException('no mask'));

        $this->assertSame('mail [e-mail]', Masked::text('mail ada@example.com'));
        Exceptions::assertReportedCount(1);
    }

    // Fails without: null where the fallback throws too, in place of the throw
    public function test_nothing_is_given_where_both_throw(): void
    {
        Exceptions::fake();

        $this->assertNull(Masked::orByPattern(
            fn () => throw new \RuntimeException('first'),
            fn () => throw new \RuntimeException('second'),
        ));
        Exceptions::assertReportedCount(2);
    }
}
