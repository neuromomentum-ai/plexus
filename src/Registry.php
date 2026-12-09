<?php

namespace NeuroMomentum\Plexus;

use Closure;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Evaluation\Fatal;
use NeuroMomentum\Plexus\Exceptions\UnknownNodeType;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Nodes\NodeType;

class Registry
{
    /** @var array<string, NodeType> */
    private array $nodes = [];

    /** @var array<string, array{Closure, list<string>}> */
    private array $guards = [];

    /** @var array<string, array{Closure, list<string>, ?Closure}> */
    private array $checks = [];

    /** The four kinds of component a graph can name; a version under any other name is a global. */
    private const KINDS = ['node', 'tool', 'guard', 'history'];

    /** @var array<string, string> by component, `<kind>:<name>` or a global's name */
    private array $versions = [];

    /** @var array<string, Closure|string> */
    private array $tools = [];

    /** @var array<string, Closure> */
    private array $histories = [];

    /** @var array<string, Closure> */
    private array $sources = [];

    private ?Closure $actor = null;

    /** @var list<Closure> in the order registered */
    private array $settingsChecks = [];

    private ?Closure $unableToEvaluate = null;

    private ?Closure $unableToQueue = null;

    /** @param  ?string  $version  the node type's version, which enters the hash of every version whose graph holds one */
    public function node(NodeType $type, ?string $version = null): void
    {
        $this->nodes[$type->type()] = $type;
        $this->declare('node', $type->type(), $version);
    }

    public function nodeType(string $type): NodeType
    {
        return $this->nodes[$type] ?? throw UnknownNodeType::named($type);
    }

    public function has(string $type): bool
    {
        return isset($this->nodes[$type]);
    }

    /** @return list<string> */
    public function types(): array
    {
        return array_keys($this->nodes);
    }

    /**
     * @param  Closure(string, array, RunContext): string  $guard
     * @param  list<string>  $requires  the options a node must give for this guard
     * @param  (Closure(array): list<string>)|null  $validator  names what is wrong with options that are all present, as a check's does; a guard registered without one is never checked beyond `requires`, and keys it does not know are never refused
     */
    public function guard(string $name, Closure $guard, array $requires = [], ?string $version = null, ?Closure $validator = null): void
    {
        $this->guards[$name] = [$guard, $requires, $validator];
        $this->declare('guard', $name, $version);
    }

    public function hasGuard(string $name): bool
    {
        return isset($this->guards[$name]);
    }

    /** @return list<string> */
    public function guards(): array
    {
        $names = array_keys($this->guards);
        sort($names);

        return $names;
    }

    public function resolveGuard(string $name): Closure
    {
        return ($this->guards[$name] ?? throw new \OutOfBoundsException("No guard {$name} is registered."))[0];
    }

    /** @return list<string> */
    public function guardRequires(string $name): array
    {
        return ($this->guards[$name] ?? throw new \OutOfBoundsException("No guard {$name} is registered."))[1];
    }

    /** @return list<string> what is wrong with a guard's options beyond a missing one */
    public function guardProblems(string $name, array $config): array
    {
        $validator = ($this->guards[$name] ?? throw new \OutOfBoundsException("No guard {$name} is registered."))[2];

        return $validator === null ? [] : $validator($config);
    }

    /**
     * A check is an assertion an evaluation makes about a run's output; it is never part of a run.
     *
     * A check is called with (output, case, options, turns, earlier), `earlier` being the outputs of the case's earlier
     * turns, and answers null (it holds), a string (a plain miss) or a `NeuroMomentum\Plexus\Evaluation\Fatal`, which
     * fails the evaluation outright. A closure that declares only four parameters is still called, and sees four.
     *
     * Every check of a case is asked, in the order listed, until one answers Fatal: a miss does not stop the checks
     * after it, so a check must not assume the checks before it passed. A check must not throw: one that throws while
     * a set is being read is let out as it is.
     *
     * @param  Closure(array, array, array, array, array): (string|Fatal|null)  $check  (output, case, options, turns, earlier) to null, why it missed, or a Fatal
     * @param  list<string>  $requires  the options a case must give for this check
     * @param  (Closure(array): list<string>)|null  $validator  names what is wrong with options that are all present
     */
    public function check(string $name, Closure $check, array $requires = [], ?Closure $validator = null): void
    {
        $this->checks[$name] = [$check, $requires, $validator];
    }

    public function hasCheck(string $name): bool
    {
        return isset($this->checks[$name]);
    }

    /** @return list<string> */
    public function checks(): array
    {
        $names = array_keys($this->checks);
        sort($names);

        return $names;
    }

    public function resolveCheck(string $name): Closure
    {
        return ($this->checks[$name] ?? throw new \OutOfBoundsException("No check {$name} is registered."))[0];
    }

    /** @return list<string> */
    public function checkRequires(string $name): array
    {
        return ($this->checks[$name] ?? throw new \OutOfBoundsException("No check {$name} is registered."))[1];
    }

    /** @return list<string> what is wrong with a check's options beyond a missing one */
    public function checkProblems(string $name, array $config): array
    {
        $validator = ($this->checks[$name] ?? throw new \OutOfBoundsException("No check {$name} is registered."))[2];

        return $validator === null ? [] : $validator($config);
    }

    /**
     * A component's version: `<kind>:<name>` (kinds node, tool, guard, history) is that component's, as the
     * parameter of its registration gives it; any other name is a global, which every version uses, for what no
     * graph names (a shared prompt library, a client every tool calls).
     */
    public function version(string $component, string $version): void
    {
        $this->versions[$component] = $version;
    }

    /** @return array<string, string> every declared version, sorted by component */
    public function versions(): array
    {
        $versions = $this->versions;
        ksort($versions);

        return $versions;
    }

    /**
     * What a version's hash takes from the host: the globals, and the declared versions of the components it uses.
     * A component with no declared version is not in it, so a component added for another flow changes nothing here.
     *
     * @param  list<string>  $uses  components as `<kind>:<name>`
     * @return array<string, string> sorted by component
     */
    public function versionsFor(array $uses): array
    {
        $used = array_flip($uses);
        $versions = array_filter(
            $this->versions,
            fn (string $component) => isset($used[$component]) || ! $this->isOfAKind($component),
            ARRAY_FILTER_USE_KEY,
        );
        ksort($versions);

        return $versions;
    }

    private function isOfAKind(string $component): bool
    {
        foreach (self::KINDS as $kind) {
            if (str_starts_with($component, "{$kind}:")) {
                return true;
            }
        }

        return false;
    }

    /** A registration without a version leaves one declared with version() alone: the order of the calls does not matter. */
    private function declare(string $kind, string $name, ?string $version): void
    {
        if ($version !== null) {
            $this->versions["{$kind}:{$name}"] = $version;
        }
    }

    /** A tool is stored under its name as given; turning it into something a model can call is the caller's job. */
    public function tool(string $name, Closure|string $tool, ?string $version = null): void
    {
        $this->tools[$name] = $tool;
        $this->declare('tool', $name, $version);
    }

    public function hasTool(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    /** @return list<string> */
    public function tools(): array
    {
        $names = array_keys($this->tools);
        sort($names);

        return $names;
    }

    public function resolveTool(string $name): Closure|string
    {
        return $this->tools[$name] ?? throw new \OutOfBoundsException("No tool {$name} is registered.");
    }

    /** @param  Closure(Thread, RunContext): list<array{role: string, text: string}>  $builder */
    public function history(string $name, Closure $builder, ?string $version = null): void
    {
        $this->histories[$name] = $builder;
        $this->declare('history', $name, $version);
    }

    public function hasHistory(string $name): bool
    {
        return isset($this->histories[$name]);
    }

    /** @return list<string> */
    public function histories(): array
    {
        $names = array_keys($this->histories);
        sort($names);

        return $names;
    }

    public function resolveHistory(string $name): Closure
    {
        return $this->histories[$name] ?? throw new \OutOfBoundsException("No history builder {$name} is registered.");
    }

    /** @param  Closure(): list<array{name: string, text: string}>  $documents */
    public function source(string $name, Closure $documents): void
    {
        $this->sources[$name] = $documents;
    }

    /**
     * @param  Closure(Request): mixed  $resolver  one that throws is not caught: the exception is let out as it is
     */
    public function actor(Closure $resolver): void
    {
        $this->actor = $resolver;
    }

    public function actorResolver(): ?Closure
    {
        return $this->actor;
    }

    /**
     * @param  Closure(array, Flow): list<string>  $check  the settings about to be stored and the flow, to the sentences against them
     */
    public function addSettingsCheck(Closure $check): void
    {
        $this->settingsChecks[] = $check;
    }

    /** @return list<Closure> the host's checks of a flow's settings, in the order registered */
    public function settingsChecks(): array
    {
        return $this->settingsChecks;
    }

    /** @param  Closure(): mixed  $why  one that throws is not caught: the exception is let out as it is */
    public function unableToEvaluate(Closure $why): void
    {
        $this->unableToEvaluate = $why;
    }

    /** Why the host cannot evaluate now, when it says so with a sentence (as written, blanks and all); null when it says nothing, only blanks, or can. */
    public function whyUnableToEvaluate(): ?string
    {
        $why = $this->unableToEvaluate === null ? null : ($this->unableToEvaluate)();

        return is_string($why) && trim($why) !== '' ? $why : null;
    }

    /** @param  Closure(): mixed  $why  one that throws is not caught: the exception is let out as it is */
    public function unableToQueue(Closure $why): void
    {
        $this->unableToQueue = $why;
    }

    /** Why the host cannot queue a run from the dashboard now, when it says so with a sentence (as written, blanks and all); null when it says nothing, only blanks, or can. */
    public function whyUnableToQueue(): ?string
    {
        $why = $this->unableToQueue === null ? null : ($this->unableToQueue)();

        return is_string($why) && trim($why) !== '' ? $why : null;
    }

    public function hasSource(string $name): bool
    {
        return isset($this->sources[$name]);
    }

    /** @return list<string> */
    public function sources(): array
    {
        $names = array_keys($this->sources);
        sort($names);

        return $names;
    }

    /** @return list<array{name: string, text: string}> */
    public function documents(string $source): array
    {
        return ($this->sources[$source] ?? throw new \OutOfBoundsException("No source {$source} is registered."))();
    }
}
