<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TemplatePathsTest extends TestCase
{
    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function templates(): array
    {
        return [
            'one, with spaces' => ['Say {{ nodes.ask.prompt }}!', ['nodes.ask.prompt']],
            'one, without spaces' => ['{{input.text}}', ['input.text']],
            'two in one template' => ['{{ nodes.a.text }} and {{ last.text }}', ['nodes.a.text', 'last.text']],
            'a repeat is answered each time' => ['{{ input.text }}{{ input.text }}', ['input.text', 'input.text']],
            'none' => ['plain text', []],
            'empty' => ['', []],
            'braces that are no placeholder' => ['{ a } {{ }} {{ two words }} {{{ x }}} {"k": 1}', ['x']],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('templates')]
    public function test_the_paths_are_those_of_the_placeholders_in_order(string $template, array $expected)
    {
        $this->assertSame($expected, Template::paths($template));
    }

    /** @param list<string> $expected */
    #[DataProvider('templates')]
    public function test_the_paths_are_what_render_replaces(string $template, array $expected)
    {
        // Every path holds its own name, so the rendered text shows which placeholders render() replaced, in order.
        $context = new RunContext([]);
        foreach (array_unique($expected) as $path) {
            $context->set($path, "<{$path}>");
        }
        $rendered = Template::render($template, $context);

        preg_match_all('/<([a-z.]+)>/', $rendered, $found);

        $this->assertSame($expected, $found[1]);
    }
}
