<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;

interface NodeType
{
    /** The name a node carries in a graph file: 'agent', 'trigger.chat', and so on. */
    public function type(): string;

    /**
     * @return list<string> the ports a node of this config leaves by; [] ends the run
     */
    public function ports(array $config): array;

    /**
     * @return list<string> what is wrong with the config; [] when nothing
     */
    public function problems(array $config): array;

    /**
     * The components a node of this config names, as `<kind>:<name>` (kinds tool, guard, history), without the
     * node's own type: a version's hash takes their declared versions. Called while a graph is validated, so it
     * never throws, however wrong the config; a name that is not a string is left out, and problems() names it.
     *
     * @return list<string>
     */
    public function uses(array $config): array;

    public function trigger(): bool;

    public function callsModel(): bool;

    /**
     * The ports by which a cycle through this node always ends (a judge counts its retries on `fail`).
     * A cycle that leaves every node on it by a port not listed here is refused.
     *
     * @return list<string>
     */
    public function bounds(): array;

    public function run(array $config, RunContext $context): Outcome;
}
