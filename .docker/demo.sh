#!/bin/sh
# What the demo service runs (docker-compose.yml): a copy of Testbench's skeleton with a database in it, then the server.
# Without PLEXUS_DEMO_DB the database is new: migrated and seeded with the demonstration rows. With it, the database
# is a copy of the file the host handed over, mounted read-only at /demo-given.sqlite, and it is served as it is:
# nothing here migrates it or seeds it.
#
# A new database is played on the `database` queue (its `jobs` table is migrated with it): a queue worker runs in the
# background beside the server, which stays the foreground process, and writes to the container's output. The worker
# looks for a job ten times a second, so that a play starts at once to the eye (one that looks at every moment takes
# most of a processor while it waits), or once every PLEXUS_DEMO_QUEUE_SLEEP seconds when that is set (docker-compose.yml
# sets it for the demos whose tests start no play, or one alone). Should the worker stop, it says so there, and the container's
# health check (docker-compose.yml), which looks for it by the process id written to /tmp/demo/worker.pid, fails from
# then on: the container is marked unhealthy, not stopped. A database handed over has no `jobs` table and is never
# migrated, so it stays on the `sync` driver: there the dialog of an evaluation shows the console's command and no
# button to play.
set -e

if [ -n "$PLEXUS_DEMO_DB" ] && [ ! -f /demo-given.sqlite ]; then
    echo "PLEXUS_DEMO_DB names $PLEXUS_DEMO_DB, which is not a file: give the path of a SQLite file." >&2
    exit 1
fi

if [ -n "$PLEXUS_DEMO_DB" ] && [ ! -r /demo-given.sqlite ]; then
    echo "PLEXUS_DEMO_DB names $PLEXUS_DEMO_DB, which cannot be read: give a SQLite file you may read." >&2
    exit 1
fi

rm -rf /tmp/demo
cp -r vendor/orchestra/testbench-core/laravel /tmp/demo
# A page compiled from an older view would be served in place of the checkout's own.
rm -f /tmp/demo/storage/framework/views/*.php

if [ -n "$PLEXUS_DEMO_DB" ]; then
    cp /demo-given.sqlite "$DB_DATABASE"
else
    touch "$DB_DATABASE"
    vendor/bin/testbench migrate --force
    vendor/bin/testbench db:seed --class='Workbench\Database\Seeders\DemoSeeder' --force
fi

vendor/bin/testbench plexus:install

if [ -z "$PLEXUS_DEMO_DB" ]; then
    export QUEUE_CONNECTION=database
    (
        status=0
        vendor/bin/testbench queue:work database --tries=1 --sleep="${PLEXUS_DEMO_QUEUE_SLEEP:-0.1}" || status=$?
        echo "The queue worker stopped (exit $status): no evaluation started in the browser will be played." >&2
    ) &
    echo $! > /tmp/demo/worker.pid
fi

exec vendor/bin/testbench serve --host=0.0.0.0 --port=8000
