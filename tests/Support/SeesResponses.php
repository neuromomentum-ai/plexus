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
        // Only the response is kept, never its request: the key travels in a request header, and a response body holds nothing of it.
        Event::listen(ResponseReceived::class, function (ResponseReceived $event) {
            // A thought's signature may be longer than all that is kept, and the stop reason and the usage come after it.
            $body = preg_replace('/("signature"\s*:\s*"[^"]{40})[^"]+"/', '$1…"', $event->response->body()) ?? $event->response->body();
            $this->responses[] = [$event->response->status(), mb_substr($body, 0, 4000)];
        });
    }

    /** How many responses have been received since seeResponses(), a refusal that laravel/ai may retry among them. */
    protected function responsesCount(): int
    {
        return count($this->responses);
    }

    /** How many of them were answers: a status below 400. A busy provider's refusal, retried once by laravel/ai, is not one. */
    protected function answersCount(): int
    {
        return count(array_filter($this->responses, fn (array $response) => $response[0] < 400));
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
