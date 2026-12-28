<?php

namespace NeuroMomentum\Plexus\Nodes;

use Closure;
use Illuminate\Contracts\Container\Container;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;
use NeuroMomentum\Plexus\Registry;

/** Runs a registered laravel/ai tool itself, outside any model call: "decide, then act". */
class ToolNode extends Node
{
    public function __construct(private readonly Registry $registry, private readonly Container $container) {}

    /**
     * A registered tool as laravel/ai can run it: a class name is made by the container, a closure is
     * called; whatever comes out must be a Tool.
     */
    public static function resolve(Registry $registry, Container $container, string $name): Tool
    {
        $registered = $registry->resolveTool($name);

        if (is_string($registered) && ! class_exists($registered)) {
            throw new \UnexpectedValueException("The tool \"{$name}\" names a class that does not exist: {$registered}.");
        }

        $tool = $registered instanceof Closure ? $registered() : $container->make($registered);

        if (! $tool instanceof Tool) {
            throw new \UnexpectedValueException("The tool \"{$name}\" did not resolve to a ".Tool::class.'.');
        }

        return $tool;
    }

    public function type(): string
    {
        return 'tool';
    }

    public function canTryAgain(): bool
    {
        return true;
    }

    public function ports(array $config): array
    {
        return ['out'];
    }

    public function uses(array $config): array
    {
        return is_string($config['tool'] ?? null) ? ["tool:{$config['tool']}"] : [];
    }

    public function problems(array $config): array
    {
        $problems = [];

        if (! is_string($config['tool'] ?? null) || ! $this->registry->hasTool($config['tool'])) {
            $problems[] = 'no tool is registered as "'.(is_string($config['tool'] ?? null) ? $config['tool'] : '').'"';
        }

        $arguments = $config['arguments'] ?? [];
        if (! is_array($arguments)) {
            $problems[] = 'arguments must be a map of names to templates';
        } else {
            foreach ($arguments as $name => $template) {
                if (! is_string($name) || ! is_string($template)) {
                    $problems[] = 'arguments must be a map of names to templates';
                    break;
                }
            }
        }

        return $problems;
    }

    /** @return list<array{key: string, label: string, kind: string, help?: string, options?: string|array<int|string, string>}> */
    public function form(): array
    {
        return [
            ['key' => 'tool', 'label' => 'Tool', 'kind' => 'choice', 'help' => 'The name of a registered tool. Required.', 'options' => 'tools'],
            ['key' => 'arguments', 'label' => 'Arguments', 'kind' => 'arguments', 'help' => 'The arguments the tool takes, as the tool names them. Each reaches the tool as a text.'],
        ];
    }

    /** Each argument is a template; the tool's name is not. */
    public function reads(array $config): array
    {
        $paths = [];
        foreach (is_array($config['arguments'] ?? null) ? $config['arguments'] : [] as $template) {
            array_push($paths, ...self::placeholders($template));
        }

        return $paths;
    }

    public function gives(array $config): ?array
    {
        return [['path' => 'result', 'type' => 'string']];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        $arguments = [];
        foreach ($config['arguments'] ?? [] as $name => $template) {
            $arguments[$name] = Template::render($template, $context);
        }

        $context->given(['arguments' => $arguments]);

        $result = self::resolve($this->registry, $this->container, $config['tool'])->handle(new Request($arguments));

        return new Outcome('out', ['result' => (string) $result]);
    }
}
