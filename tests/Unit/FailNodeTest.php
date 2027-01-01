<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Nodes\FailNode;
use NeuroMomentum\Plexus\Tests\TestCase;

class FailNodeTest extends TestCase
{
    // Fails without: the class, its empty ports, its one field, what the message reads and the problem of a message that is no text.
    public function test_it_has_no_ports_one_template_field_and_one_problem(): void
    {
        $fail = new FailNode;

        $this->assertSame(['fail', [], false], [$fail->type(), $fail->ports([]), $fail->canFail()]);
        $help = 'What the failed run says went wrong. It stands on the run\'s page and in the mail of a failed run.';
        $field = ['key' => 'message', 'label' => 'Message', 'kind' => 'long_text', 'help' => $help, 'template' => true];
        $this->assertSame([$field], $fail->form());
        $this->assertSame(['input.text'], $fail->reads(['message' => 'No news about {{ input.text }}.']));
        $this->assertSame([], $fail->reads([]));
        $this->assertSame([], $fail->problems([]));
        $this->assertSame(['message must be a template string'], $fail->problems(['message' => ['a']]));
    }
}
