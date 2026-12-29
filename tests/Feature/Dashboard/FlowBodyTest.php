<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\NotFound;
use NeuroMomentum\Plexus\Http\FlowBody;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** The flow a write is for, read before the body it sends. */
class FlowBodyTest extends TestCase
{
    use RefreshDatabase;

    private Flow $flow;

    protected function setUp(): void
    {
        parent::setUp();
        $this->flow = Flow::create(['slug' => 'decide', 'name' => 'Decide']);
    }

    private static function sent(string $content, string $type = 'application/json'): Request
    {
        return Request::create('/', 'PUT', [], [], [], ['CONTENT_TYPE' => $type], $content);
    }

    /** @return array{0: int, 1: array<string, mixed>} the status and the body of a refusal */
    private function refusal(array|JsonResponse $answer): array
    {
        $this->assertInstanceOf(JsonResponse::class, $answer);

        return [$answer->getStatusCode(), $answer->getData(true)];
    }

    // Fails without: the flow looked for before anything is asked of the body.
    public function test_a_flow_that_is_not_there_is_a_404_whatever_the_body_is(): void
    {
        $this->assertSame(NotFound::pair(), $this->refusal(FlowBody::read(self::sent('x=1', 'text/plain'), 'nowhere')));
    }

    // Fails without: the refusal of a body, with the caller's own bound, answered for a flow that is there.
    public function test_a_body_that_is_refused_is_answered_with_its_refusal(): void
    {
        $notJson = FlowBody::read(self::sent('x=1', 'text/plain'), 'decide');
        $this->assertSame([415, ['message' => JsonBody::NOT_JSON]], $this->refusal($notJson));
        $tooLong = FlowBody::read(self::sent('{"a":1}'), 'decide', 6);
        $this->assertSame([413, ['message' => JsonBody::tooLong(6)]], $this->refusal($tooLong));
    }

    // Fails without: the flow and the fields of its body handed on together.
    public function test_a_good_body_is_read_with_its_flow(): void
    {
        $read = FlowBody::read(self::sent('{"a":{"b":1}}'), 'decide');

        $this->assertIsArray($read);
        $this->assertTrue($this->flow->is($read['flow']));
        $this->assertSame(['a' => ['b' => 1]], $read['body']);
    }
}
