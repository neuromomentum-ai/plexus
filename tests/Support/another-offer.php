<?php

use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Dashboard\OfferWriting;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\PlexusServiceProvider;
use Orchestra\Testbench\Foundation\Application;

ini_set('display_errors', 'stderr');

/*
 * Another process that saves a flow's offer as the dashboard does, on MariaDB, MySQL or PostgreSQL. It speaks on its
 * standard output: "held" once it has its flow's row, where it waits two seconds, then the save's answer as JSON.
 *
 * php another-offer.php <connection as JSON> <flow id> <tool as JSON>
 */
require __DIR__.'/../../vendor/autoload.php';

[$_, $connection, $flow, $tool] = $argv;
$app = Application::create(options: ['extra' => ['providers' => [PlexusServiceProvider::class]]]);
$app['config']->set('database.connections.testing', json_decode($connection, true));
$app['config']->set('database.default', 'testing');

$row = Flow::query()->findOrFail($flow);
$held = false;
DB::listen(function ($query) use (&$held) {
    // The flow's own row, not the lock of the offers, which PostgreSQL asks `for no key update`.
    if (! $held && str_ends_with($query->sql, 'for update')) {
        $held = true;
        fwrite(STDOUT, "held\n");
        fflush(STDOUT);
        sleep(2);
    }
});

$answer = app(OfferWriting::class)->save($row, json_decode($tool, true), OfferWriting::stamp($row), null);
fwrite(STDOUT, json_encode($answer)."\n");
