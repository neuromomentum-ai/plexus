<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\Artisan;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Plexus;

/** A flow whose one version starts at a schedule trigger and is active, its schedules, and a tick of the command. */
trait ScheduledFlow
{
    use QueuedFlow;

    /**
     * The fixture `decide` under $slug, its agent on the priced model m1, its graph starting at $trigger and its one
     * version active, with these schedules beside $settings. The queue is one that plays later (Testbench's own is
     * `sync`, where the command starts nothing): a test fakes it or works it. The flow made last is $this->flow.
     */
    private function scheduled(array $schedules, array $settings = [], string $trigger = 'trigger.schedule', string $slug = 'decide'): Flow
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]], 'plexus.queue.connection' => 'database']);
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['flow'] = ['slug' => $slug, 'name' => ucfirst($slug)];
        $file['version']['graph']['nodes'][0]['type'] = $trigger;
        $file['version']['graph']['nodes'][1]['config']['model'] = 'm1';
        $this->version = $this->app->make(Plexus::class)->import($file);
        $this->version->flow->update(['settings' => $settings + ['schedules' => $schedules], 'active_version_id' => $this->version->getKey()]);

        return $this->flow = $this->version->flow->fresh();
    }

    private function entry(string $name = 'monday-morning', string $cron = '0 8 * * 1', string $timezone = 'Europe/Vilnius', array $input = ['text' => 'Summarise last week.'], bool $on = true): array
    {
        return ['name' => $name, 'cron' => $cron, 'timezone' => $timezone, 'input' => $input, 'on' => $on];
    }

    /** One run of the command, at this instant when one is given (UTC, the suite's zone): its exit code and its lines. */
    private function tick(?string $at = null): array
    {
        if ($at !== null) {
            $this->travelTo($at);
        }
        $code = Artisan::call('plexus:schedule');

        return [$code, array_values(array_filter(explode("\n", Artisan::output()), fn (string $line) => $line !== ''))];
    }
}
