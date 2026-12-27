<?php

namespace NeuroMomentum\Plexus\Tests\Support;

/** Reads the dashboard's logo out of its source, for the drawings of it that stand outside the dashboard. */
trait ReadsTheMark
{
    /** @return list<string> the logo's path, then its three routes, as `mark.ts` writes them */
    private function dashboardsMark(): array
    {
        $source = file_get_contents(__DIR__.'/../../resources/dashboard/src/mark.ts');
        preg_match("/LOGO_PATH = '([^']+)'/", $source, $logo);
        preg_match('/MARK_ROUTES = \[(.*?)\]/s', $source, $routes);
        preg_match_all("/'([^']+)'/", $routes[1] ?? '', $route);

        return [$logo[1] ?? '', ...$route[1]];
    }
}
