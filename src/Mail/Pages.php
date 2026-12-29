<?php

namespace NeuroMomentum\Plexus\Mail;

use Illuminate\Support\Facades\Route;
use NeuroMomentum\Plexus\Runs\RunStatus;

/** The addresses of the dashboard's pages a mail links to. */
final class Pages
{
    /** What a mail says in place of a link where the dashboard is off. */
    public const string OFF = "This application's Plexus dashboard is off, so this mail has no link.";

    /** The same, naming the run the mail is of. */
    public static function offFor(int|string $run, string $slug): string
    {
        return self::OFF." Run {$run} of flow {$slug}.";
    }

    /** The words of the button that opens a run's page. */
    public static function openRun(int|string $id): string
    {
        return "Open run {$id}";
    }

    /** The address of a run's page; null with the dashboard off. */
    public static function run(int|string $id): ?string
    {
        return self::page('runs/'.$id);
    }

    /** The address of the Runs page with a flow's failed runs; null with the dashboard off. */
    public static function failedRuns(string $slug): ?string
    {
        return self::page('runs', ['flow' => $slug, 'status' => RunStatus::FAILED]);
    }

    /** @param  array<string, string>  $query */
    private static function page(string $view, array $query = []): ?string
    {
        return Route::has('plexus.shell') ? route('plexus.shell', ['view' => $view] + $query) : null;
    }
}
