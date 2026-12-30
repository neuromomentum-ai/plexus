<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Nodes\FailureSettings;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\NodeType;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;

class FailureSettingsTest extends TestCase
{
    // Fails without: canFail() and canTryAgain() on Node, with their overrides
    public function test_which_built_types_can_fail_and_which_are_tried_again(): void
    {
        $registry = $this->app->make(Registry::class);
        $types = array_map($registry->nodeType(...), $registry->types());
        $names = fn (callable $holds) => array_values(array_map(fn (NodeType $type) => $type->type(), array_filter($types, $holds)));

        $this->assertEqualsCanonicalizing(['agent', 'judge', 'classify', 'guard', 'approval', 'tool', 'transform', 'foreach'], $names(FailureSettings::canFail(...)));
        $this->assertEqualsCanonicalizing(['agent', 'judge', 'classify', 'tool'], $names(FailureSettings::canTryAgain(...)));
    }

    // Fails without: the default for a type that has no such methods
    public function test_a_type_that_does_not_extend_the_base_class_has_both(): void
    {
        $model = $this->bare(trigger: false, callsModel: true);
        $trigger = $this->bare(trigger: true, callsModel: false);

        $this->assertSame([true, true], [FailureSettings::canFail($model), FailureSettings::canTryAgain($model)]);
        $this->assertSame([false, false], [FailureSettings::canFail($trigger), FailureSettings::canTryAgain($trigger)]);
    }

    // Fails without: canTryAgain() asking canFail() of a type that does not extend the base class
    public function test_a_hosts_trigger_that_calls_a_model_is_never_tried_again(): void
    {
        $type = $this->bare(trigger: true, callsModel: true);

        $this->assertSame([[], 0], [FailureSettings::form($type), FailureSettings::tries($type, ['try_again' => 2])]);
    }

    // Fails without: canTryAgain() on Node asking canFail()
    public function test_a_hosts_trigger_that_extends_the_base_class_is_never_tried_again(): void
    {
        $type = new class extends Node
        {
            public function type(): string
            {
                return 'host.trigger';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function trigger(): bool
            {
                return true;
            }

            public function callsModel(): bool
            {
                return true;
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out', []);
            }
        };

        $this->assertSame([[], 0], [FailureSettings::form($type), FailureSettings::tries($type, ['try_again' => 2])]);
    }

    // Fails without: FailureSettings::without()
    public function test_both_keys_are_taken_out_and_every_other_is_kept(): void
    {
        $this->assertSame(
            ['model' => 'm1', 'error' => 'kept'],
            FailureSettings::without(['model' => 'm1', 'try_again' => 2, 'error' => 'kept', 'on_failure' => 'error']),
        );
    }

    // Fails without: the check of the value in FailureSettings::tries()
    public function test_a_value_that_is_no_number_of_tries_is_none(): void
    {
        $type = $this->bare(trigger: false, callsModel: true);
        $tries = fn (array $config) => FailureSettings::tries($type, $config);

        $this->assertSame([1, 3], [$tries(['try_again' => 1]), $tries(['try_again' => 3])]);
        $this->assertSame([0, 0, 0, 0, 0], array_map($tries, [['try_again' => 0], ['try_again' => 4], ['try_again' => '2'], ['try_again' => true], []]));
    }

    // Fails without: leaves() and tries() asking what the type can do before they read the key
    public function test_a_key_on_a_type_that_does_not_show_it_is_ignored(): void
    {
        $registry = $this->app->make(Registry::class);
        $config = ['try_again' => 2, 'on_failure' => 'error'];
        $read = fn (string $type) => [FailureSettings::tries($registry->nodeType($type), $config), FailureSettings::leaves($registry->nodeType($type), $config)];

        $this->assertSame([2, true], $read('agent'));
        $this->assertSame([0, true], $read('guard'));
        $this->assertSame([0, false], $read('output'));
    }

    private function bare(bool $trigger, bool $callsModel): NodeType
    {
        return new class($trigger, $callsModel) implements NodeType
        {
            public function __construct(private readonly bool $isTrigger, private readonly bool $calls) {}

            public function type(): string
            {
                return 'host.bare';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function problems(array $config): array
            {
                return [];
            }

            public function uses(array $config): array
            {
                return [];
            }

            public function trigger(): bool
            {
                return $this->isTrigger;
            }

            public function callsModel(): bool
            {
                return $this->calls;
            }

            public function bounds(): array
            {
                return [];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out', []);
            }
        };
    }
}
