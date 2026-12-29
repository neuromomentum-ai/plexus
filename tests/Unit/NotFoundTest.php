<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Dashboard\NotFound;
use NeuroMomentum\Plexus\Tests\TestCase;

class NotFoundTest extends TestCase
{
    // Fails without: one body for what is not there, which names what is gone only where the caller says it.
    public function test_the_body_is_the_sentence_and_what_is_gone_when_it_is_said(): void
    {
        $this->assertSame(['message' => 'Not found.'], NotFound::body());
        $this->assertSame(['message' => 'Not found.', 'gone' => 'base'], NotFound::body('base'));
    }

    // Fails without: the 404 that carries that body, with what is gone handed on.
    public function test_the_answer_is_a_404_with_the_body(): void
    {
        foreach ([null, 'document'] as $gone) {
            $answer = NotFound::answer($gone);

            $this->assertSame([404, NotFound::body($gone)], [$answer->getStatusCode(), $answer->getData(true)]);
        }
    }

    // Fails without: the status and the body as a writer hands them to its controller.
    public function test_the_pair_is_the_status_and_the_body(): void
    {
        $this->assertSame([404, NotFound::body()], NotFound::pair());
    }
}
