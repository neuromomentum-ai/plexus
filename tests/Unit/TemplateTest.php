<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;
use PHPUnit\Framework\TestCase;

class TemplateTest extends TestCase
{
    public function test_a_path_renders_the_value_in_the_run()
    {
        $context = new RunContext(['text' => 'hello']);

        $this->assertSame('hello!', Template::render('{{ input.text }}!', $context));
    }

    public function test_an_array_renders_as_json()
    {
        $context = new RunContext([]);
        $context->put('a', ['list' => [1, 2]]);

        $this->assertSame('[1,2]', Template::render('{{ nodes.a.list }}', $context));
    }

    public function test_a_missing_value_renders_as_nothing()
    {
        $this->assertSame('', Template::render('{{ nothing.here }}', new RunContext([])));
    }

    public function test_text_without_braces_is_unchanged()
    {
        $this->assertSame('plain text', Template::render('plain text', new RunContext([])));
    }

    public function test_last_follows_the_node_that_ran_most_recently()
    {
        $context = new RunContext([]);
        $context->put('a', ['text' => 'first']);
        $context->put('b', ['text' => 'second']);

        $this->assertSame('second', Template::render('{{ last.text }}', $context));
        $this->assertSame('first', Template::render('{{nodes.a.text}}', $context));
    }

    // Fails without: Template::text(), which render() writes each value with
    public function test_a_value_is_written_as_text_by_one_code(): void
    {
        $texts = [[null, ''], [true, 'true'], [false, 'false'], [12.5, '12.5'], ['hello', 'hello'], [['a/b', 'č'], '["a/b","č"]']];

        foreach ($texts as [$value, $text]) {
            $this->assertSame($text, Template::text($value));
            $this->assertSame("<{$text}>", Template::render('<{{ input.value }}>', new RunContext(['value' => $value])));
        }
    }
}
