<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\TestCase;

class StoredWordsTest extends TestCase
{
    use RefreshDatabase;

    // Fails without: a model's attributes kept plain strings, no enum and no cast; a host compares them with === 'done'.
    public function test_each_word_a_host_reads_comes_back_from_its_row_as_the_same_string()
    {
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $version = $this->app->make(Plexus::class)->import($file);

        $state = Version::find($version->getKey())->state;
        $this->assertIsString($state);
        $this->assertSame('draft', $state);
        Version::whereKey($version->getKey())->update(['state' => 'retired']);
        $state = Version::find($version->getKey())->state;
        $this->assertIsString($state);
        $this->assertSame('retired', $state);

        $run = Run::create([
            'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'schedule', 'status' => 'failed',
            'failure' => 'limit', 'input' => [], 'started_at' => now(),
        ]);
        $read = Run::find($run->getKey());
        foreach ([['status', 'failed'], ['failure', 'limit'], ['triggered_by', 'schedule']] as [$column, $word]) {
            $this->assertIsString($read->$column);
            $this->assertSame($word, $read->$column);
        }

        $evaluation = Evaluation::create(['flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'version_hash' => $version->hash, 'cases_hash' => str_repeat('b', 64), 'status' => 'passed', 'runs' => 1, 'started_at' => now(), 'finished_at' => now()->addHour()]);
        $result = $evaluation->results()->create(['case_id' => 'a', 'group' => 'g', 'run_index' => 1, 'result' => 'warn', 'checks_passed' => true]);

        $status = Evaluation::find($evaluation->getKey())->status;
        $this->assertIsString($status);
        $this->assertSame('passed', $status);
        $played = EvaluationResult::find($result->getKey())->result;
        $this->assertIsString($played);
        $this->assertSame('warn', $played);
    }
}
