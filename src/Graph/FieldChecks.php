<?php

namespace NeuroMomentum\Plexus\Graph;

use NeuroMomentum\Plexus\Nodes\Fields;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Registry;

/** What a draft's save and the live check ask of a node's fields beyond the type's own problems. */
final class FieldChecks
{
    /**
     * By node id, worded without the id: a guard's validator's sentences, and `{label} does not compile` for each
     * pattern of the type's form, and of the guard's fields where it has no validator. Reads raw nodes and never throws.
     *
     * @return array<int|string, list<string>>
     */
    public static function problems(array $nodes, Registry $registry): array
    {
        $problems = [];
        foreach ($nodes as $node) {
            $id = is_array($node) ? ($node['id'] ?? null) : null;
            $type = is_array($node) ? ($node['type'] ?? null) : null;
            $config = is_array($node) ? ($node['config'] ?? []) : null;
            if (! is_string($id) || ! is_string($type) || ! $registry->has($type) || ! is_array($config)) {
                continue;
            }

            $said = self::uncompiled(self::form($registry, $type), $config);
            if ($type === 'guard') {
                $said = [...$said, ...self::guardProblems($registry, $config)];
            }
            foreach ($said as $sentence) {
                $problems[$id][] = $sentence;
            }
        }

        return $problems;
    }

    /**
     * What a guard's validator says of the node's options, or where the guard has none, its fields' patterns that do not
     * compile. A key the validator does not know is its own business; a validator that throws is named by its class.
     *
     * @return list<string>
     */
    private static function guardProblems(Registry $registry, array $config): array
    {
        $use = $config['use'] ?? null;
        if (! is_string($use) || ! $registry->hasGuard($use)) {
            return [];
        }
        if (! $registry->guardValidates($use)) {
            return self::uncompiled($registry->guardFields($use), $config);
        }
        // A validator names what is wrong with options that are all given; a missing one is said by the guard node.
        if ($registry->guardMissing($use, $config) !== []) {
            return [];
        }

        try {
            $said = $registry->guardProblems($use, $config);
        } catch (\Throwable $e) {
            return ["the guard {$use} could not check its options (".(new \ReflectionClass($e))->getShortName().')'];
        }

        return array_values(array_filter($said, 'is_string'));
    }

    /** @return list<array<string, mixed>> the form of a registered type, none where it is no `Node` or its form throws */
    private static function form(Registry $registry, string $type): array
    {
        $nodeType = $registry->nodeType($type);
        if (! $nodeType instanceof Node) {
            return [];
        }

        try {
            $form = $nodeType->form();
        } catch (\Throwable) {
            return [];
        }

        return is_array($form) ? $form : [];
    }

    /**
     * `{label} does not compile` for each pattern these fields find in $config that is a string and does not compile.
     * An empty one is left to what refuses it where it must be given, as one that is no string is left to the type.
     *
     * @return list<string>
     */
    private static function uncompiled(array $fields, array $config): array
    {
        $problems = [];
        foreach (Fields::patterns($fields, $config) as ['label' => $label, 'pattern' => $pattern]) {
            if (is_string($pattern) && $pattern !== '' && @preg_match($pattern, '') === false) {
                $problems[] = "{$label} does not compile";
            }
        }

        return $problems;
    }
}
