<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * What the live twins of ThroughTheBox share: the key is read from the environment variable KEY that the class names,
 * without which the test is skipped, and each journey's evidence goes to the error stream, whether it passed or failed.
 */
trait PlaysOnTheRealModel
{
    use SeesResponses;

    protected function setUp(): void
    {
        parent::setUp();

        $key = getenv(self::KEY);
        if (! is_string($key) || $key === '') {
            $this->markTestSkipped(self::KEY.' is not set.');
        }

        // Given to the SDK here, in memory, for this test only.
        config(['ai.providers.'.$this->answering()['provider'].'.key' => $key]);
        Http::allowStrayRequests();
        $this->seeResponses();

        // A refusal's words must reach the reader whole. A response body carries nothing of the request's headers, where the key travels.
        RequestException::truncateAt(4000);
    }

    protected function tearDown(): void
    {
        // Laravel has no reader for the old limit: truncate() puts back the default, 120. Safe after a skipped setUp too.
        RequestException::truncate();

        parent::tearDown();
    }

    /** The real model answers what it is asked: the replies of the faked twin are not used. */
    protected function reach(array $replies): void {}

    protected function ended(string $journey, array $runs, bool $passed): void
    {
        fwrite(STDERR, $this->evidence($journey, $runs, $passed));
    }
}
