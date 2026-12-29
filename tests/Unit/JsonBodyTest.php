<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Tests\TestCase;

class JsonBodyTest extends TestCase
{
    // Fails without: one reading of a body's text, which gives the fields or the one sentence that refuses them.
    public function test_a_text_is_read_to_its_fields_or_to_the_sentence_that_refuses_it(): void
    {
        $nested = fn (int $levels) => str_repeat('{"a":', $levels - 1).'{}'.str_repeat('}', $levels - 1);

        $this->assertSame([], JsonBody::read('{}'));
        $this->assertSame(['a' => 2], JsonBody::read(" \t\r\n{\"a\":1,\"a\":2}"), 'Blanks before the brace, and the last of two alike keys.');
        $this->assertSame(["\0a" => 1], JsonBody::read('{"\u0000a":1}'), 'A key that no property can have.');
        $this->assertIsArray(JsonBody::read($nested(32)));

        $this->assertSame('The body may nest at most 32 levels deep.', JsonBody::read($nested(33)));
        foreach (['', 'not json', 'null', '7', '"text"', '[]', ' [{"a":1}]'] as $content) {
            $this->assertSame('The body must be a JSON object.', JsonBody::read($content), $content);
        }
        $this->assertSame('A number in the body is not finite.', JsonBody::read('{"a":[1e999]}'));
    }

    // Fails without: a caller's own bound, named in its sentence, and the order: the type, the length, the shape.
    public function test_a_caller_gives_its_own_bound_and_the_type_is_asked_before_it_and_the_shape_after(): void
    {
        $said = function (string $content, string $type, int ...$bound): array {
            $answer = JsonBody::object(Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => $type], $content), ...$bound);

            return $answer instanceof JsonResponse ? [$answer->getStatusCode(), $answer->getData(true)] : $answer;
        };

        $this->assertSame([415, ['message' => JsonBody::NOT_JSON]], $said('not json', 'text/plain', 7));
        $this->assertSame([413, ['message' => 'The body is larger than 7 bytes.']], $said('not json', 'application/json', 7));
        $this->assertSame([422, ['message' => 'The body must be a JSON object.']], $said('not json', 'application/json', 8));
        $this->assertSame(['a' => 1], $said('{"a":1}', 'application/json', 7));
        $this->assertSame([413, ['message' => 'The body is larger than 262144 bytes.']], $said(str_repeat('x', 262145), 'application/json'));
    }

    // Fails without: the type of a body asked in one place, and an empty body let past only where it may be left out.
    public function test_a_body_not_sent_as_json_is_refused_unless_it_is_empty_and_may_be(): void
    {
        $status = fn (string $content, ?string $type, bool ...$orEmpty): ?int => JsonBody::unlessJson(
            Request::create('/', 'GET', [], [], [], $type === null ? [] : ['CONTENT_TYPE' => $type], $content),
            ...$orEmpty,
        )?->getStatusCode();

        foreach ([false, true] as $orEmpty) {
            $this->assertNull($status('{}', 'application/json', $orEmpty));
            $this->assertSame(415, $status('{}', 'text/plain', $orEmpty));
        }
        $this->assertSame(415, $status('', null));
        $this->assertNull($status('', null, true));
    }
}
