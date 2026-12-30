<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use Closure;
use NeuroMomentum\Plexus\Engine\Loops;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class LoopsTest extends TestCase
{
    /** @return array<string, array{0: Closure(RunContext): mixed}> a call that throws, given what a run holds */
    public static function faults(): array
    {
        return [
            'the list' => [fn (RunContext $context) => Loops::open($context, 'many', false, ['SECRET-4711'])],
            'what an item gave' => [fn (RunContext $context) => Loops::closeItem($context, 'SECRET-4711')],
        ];
    }

    // Fails without: #[\SensitiveParameter] on the list of open() and on what closeItem() is given
    #[DataProvider('faults')]
    public function test_a_fault_holds_nothing_of_the_run_in_its_trace(Closure $faults): void
    {
        $context = new RunContext([]);
        $context->nodeId = 'each_item';
        $context->set(Loops::KEY.'.places.each_item', 'no place');
        $ignored = ini_set('zend.exception_ignore_args', '0');
        try {
            $faults($context);
            $this->fail('Nothing was thrown.');
        } catch (\Error $error) {
            $call = $error->getTrace()[0];
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignored);
        }

        $this->assertSame(Loops::class, $call['class']);
        $this->assertStringNotContainsString('SECRET-4711', json_encode($call['args'], JSON_THROW_ON_ERROR));
    }
}
