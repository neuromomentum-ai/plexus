<?php

namespace NeuroMomentum\Plexus\Triggers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use NeuroMomentum\Plexus\Nodes\RecordTrigger;

/**
 * Attaches a class's listeners once, however many sources name it. By the event's name, with nothing asked of the
 * class: a model has no dispatcher until the database's provider has booted, and its own created() then attaches none.
 */
final class Listening
{
    /** @var array<string, true> by the model's class */
    private array $records = [];

    /** @var array<string, true> by the event's class */
    private array $events = [];

    public function record(string $class): void
    {
        if (isset($this->records[$class])) {
            return;
        }
        $this->records[$class] = true;

        foreach (RecordTrigger::EVENTS as $event) {
            Event::listen("eloquent.{$event}: {$class}", static function (mixed $model = null) use ($event) {
                if ($model instanceof Model) {
                    app(Firings::class)->ofRecord($event, $model);
                }

                return null;
            });
        }
    }

    public function event(string $class): void
    {
        if (isset($this->events[$class])) {
            return;
        }
        $this->events[$class] = true;

        // Laravel lets an event be raised by its class's name alone, with any payload or none.
        Event::listen($class, static function (mixed $event = null) use ($class) {
            if (is_object($event)) {
                app(Firings::class)->ofEvent($class, $event);
            }

            return null;
        });
    }
}
