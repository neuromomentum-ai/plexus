<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Carbon\CarbonImmutable;
use NeuroMomentum\Plexus\Models\FailureMail;
use NeuroMomentum\Plexus\Tests\Support\TwoSessions;
use NeuroMomentum\Plexus\Tests\TestCase;

/** Two sessions that note failed runs of one flow at once, each with the package's own code. */
class FailureMailSessionsTest extends TestCase
{
    use TwoSessions;

    private const FLOW = 7;

    private const NOW = '2026-12-30 08:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->twoSessionsOnly('pgsql');
        $this->artisan('migrate:fresh');
        $this->beforeApplicationDestroyed(fn () => FailureMail::query()->delete());
    }

    private function note(int $run): array
    {
        $now = CarbonImmutable::parse(self::NOW, 'UTC');

        return FailureMail::note(self::FLOW, $run, $now, $now);
    }

    /**
     * Notes $run while the other process, which notes $theirs, stands before its first statement that matches $pattern.
     *
     * @return array{array<string, mixed>, array<string, mixed>, float} this note's answer, the other's, and how many
     *                                                                  seconds this one took
     */
    private function noteBeside(int $run, int $theirs, string $pattern): array
    {
        $noted = [(string) self::FLOW, (string) $theirs, self::NOW];
        [$process, $pipes, $first] = $this->startProcess('another-note.php', $pattern, ...$noted);
        try {
            $this->assertSame('at', $first, 'The other process: '.$this->processErrors($pipes));
            $started = microtime(true);
            $answer = $this->note($run);
            $took = microtime(true) - $started;
            $other = json_decode((string) fgets($pipes[1]), true);
            $this->assertIsArray($other, 'The other process: '.$this->processErrors($pipes));
        } finally {
            $this->endProcess($process, $pipes);
        }

        return [$answer, $other, $took];
    }

    // Fails without: the lock on the flow's row, under which note() reads whether an hour is open
    public function test_of_two_runs_noted_at_once_one_is_first_and_the_other_is_held(): void
    {
        // The other has the row locked and has not written its hour yet.
        [$mine, $theirs, $took] = $this->noteBeside(2, 1, '/^update .* set .run_id./');

        $this->assertSame([false, true], [$mine['first'], $theirs['first']]);
        $this->assertGreaterThanOrEqual(1.5, $took, 'The note did not wait.');
        $this->assertSame([1, [2]], [FailureMail::sole()->run_id, FailureMail::sole()->held]);
    }

    // Fails without: the row made before note()'s transaction begins; made in it, the two deadlock (seen on MariaDB)
    public function test_two_runs_noted_at_once_in_an_open_hour_are_both_held(): void
    {
        $this->note(1);

        // The other has made sure of the row and has not locked it yet.
        [$mine, $theirs] = $this->noteBeside(3, 2, '/^update .* set .flow_id./');

        $this->assertSame([false, false], [$mine['first'], $theirs['first']]);
        $this->assertEqualsCanonicalizing([2, 3], FailureMail::sole()->held);
    }
}
