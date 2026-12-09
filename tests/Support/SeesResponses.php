<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Event;

/**
 * Keeps the status and the body of each HTTP response a test receives, to show what a provider really answered.
 */
trait SeesResponses
{
    /** @var list<array{int, string}> */
    private array $responses = [];

    protected function seeResponses(): void
    {
        $this->responses = [];
        // Only the response is kept, never its request: the key travels in the x-goog-api-key request header, and a response body holds nothing of it.
        Event::listen(ResponseReceived::class, function (ResponseReceived $event) {
            $this->responses[] = [$event->response->status(), mb_substr($event->response->body(), 0, 4000)];
        });
    }

    protected function responsesSeen(): string
    {
        if ($this->responses === []) {
            return 'No response was received.';
        }

        $lines = [];
        foreach ($this->responses as $i => [$status, $body]) {
            $lines[] = ($i + 1).". HTTP {$status}: {$body}";
        }

        return implode(PHP_EOL, $lines);
    }
}
