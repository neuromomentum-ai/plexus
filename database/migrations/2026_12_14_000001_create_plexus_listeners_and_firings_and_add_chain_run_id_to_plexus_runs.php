<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const RUN_INDEX = 'plexus_runs_chain_run_id_index';

    /**
     * The two tables, the foreign keys of each with the table it names, and its indexes as [columns, unique]. The
     * firings come first: the code asks for the listeners' table alone (Listener::migrated()) before it reads anything
     * else this migration makes.
     */
    private const TABLES = [
        'plexus_firings' => [
            'keys' => ['flow_id' => 'plexus_flows', 'version_id' => 'plexus_versions'],
            'indexes' => [[['pending_key'], true], [['flow_id', 'state', 'id'], false], [['state', 'due_at'], false]],
        ],
        'plexus_listeners' => [
            'keys' => ['flow_id' => 'plexus_flows'],
            'indexes' => [[['flow_id'], true], [['kind', 'source'], false]],
        ],
    ];

    public function getConnection(): ?string
    {
        return config('plexus.connection');
    }

    public function up(): void
    {
        // Each part is asked first: MariaDB, MySQL and SQLite commit a schema change at once (MariaDB and MySQL one
        // ALTER for each column, key and index), and on PostgreSQL the record is written after the migration's
        // transaction. So a start killed in between leaves some of it there, unrecorded, and the next start runs this
        // again and adds what is missing.

        // Added at the end of the table, where MariaDB and MySQL add a column without copying the table's rows, and
        // with no change to a column or a row there.
        if (! Schema::hasColumn('plexus_runs', 'chain_run_id')) {
            Schema::table('plexus_runs', function (Blueprint $table) {
                // The first run of the chain this run belongs to; null for a run that no run started and for one
                // stored where nothing wrote the column. No foreign key: a run pruned must not take the chain's others
                // with it.
                $table->unsignedBigInteger('chain_run_id')->nullable();
            });
        }
        if (! Schema::hasIndex('plexus_runs', self::RUN_INDEX)) {
            Schema::table('plexus_runs', fn (Blueprint $table) => $table->index('chain_run_id', self::RUN_INDEX));
        }

        foreach (self::TABLES as $name => $shape) {
            if (! Schema::hasTable($name)) {
                Schema::create($name, function (Blueprint $table) use ($name, $shape) {
                    if ($name === 'plexus_listeners') {
                        $this->listenerColumns($table);
                    } else {
                        $this->firingColumns($table);
                    }
                    $this->addKeys($table, $shape['keys']);
                    $this->addIndexes($table, $shape['indexes']);
                });

                continue;
            }

            $there = array_column(Schema::getForeignKeys($name), 'columns');
            $keys = array_filter($shape['keys'], fn (string $named, string $column) => ! in_array([$column], $there, true), ARRAY_FILTER_USE_BOTH);
            if ($keys !== []) {
                Schema::table($name, fn (Blueprint $table) => $this->addKeys($table, $keys));
            }

            // Asked by name and not by columns: MariaDB and MySQL make an index of their own for a foreign key. By the
            // name's end, since a host may have its tables' prefix put before it.
            $names = array_column(Schema::getIndexes($name), 'name');
            $indexes = array_filter($shape['indexes'], fn (array $index) => array_filter($names, fn (string $present) => str_ends_with($present, $this->indexName($name, $index))) === []);
            if ($indexes !== []) {
                Schema::table($name, fn (Blueprint $table) => $this->addIndexes($table, $indexes));
            }
        }
    }

    /** One row for each flow whose active version starts at a record or an event: what it listens to and since when. */
    private function listenerColumns(Blueprint $table): void
    {
        $table->id();
        $table->foreignId('flow_id');
        // record or event, and the name of the model or of the event.
        $table->string('kind', 16);
        $table->string('source', 64);
        // How many firings were recorded in trial since watched_since.
        $table->unsignedBigInteger('watched')->default(0);
        $table->dateTime('watched_since')->nullable();
    }

    /** One row for each match of a listener that waits to start a run, or that was a trial. */
    private function firingColumns(Blueprint $table): void
    {
        $table->id();
        $table->foreignId('flow_id');
        $table->foreignId('version_id');
        $table->string('kind', 16);
        $table->string('source', 64);
        $table->string('event', 16)->nullable();
        $table->string('subject', 191)->nullable();
        $table->json('input');
        $table->string('state', 16);
        // In UTC; a dateTime is no timestamp, which MariaDB before 10.10 may give ON UPDATE CURRENT_TIMESTAMP.
        $table->dateTime('due_at')->nullable();
        // Null for a trial, and unique where it is not null.
        $table->string('pending_key', 191)->nullable();
        // The origin, captured when the record or the event fired, as the run it starts would store it: the run being
        // played then, one more than its depth, and the first run of its chain. Null, 0 and null when none was played.
        $table->unsignedBigInteger('origin_run_id')->nullable();
        $table->unsignedSmallInteger('origin_depth')->default(0);
        $table->unsignedBigInteger('chain_run_id')->nullable();
        $table->dateTime('created_at')->nullable();
    }

    /** @param  array<string, string>  $keys  the table each column names */
    private function addKeys(Blueprint $table, array $keys): void
    {
        foreach ($keys as $column => $named) {
            $table->foreign($column)->references('id')->on($named)->cascadeOnDelete();
        }
    }

    /** @param  array<int, array{list<string>, bool}>  $indexes  the columns of each and whether it is unique */
    private function addIndexes(Blueprint $table, array $indexes): void
    {
        foreach ($indexes as [$columns, $unique]) {
            if ($unique) {
                $table->unique($columns);
            } else {
                $table->index($columns);
            }
        }
    }

    /** @param  array{list<string>, bool}  $index */
    private function indexName(string $table, array $index): string
    {
        return $table.'_'.implode('_', $index[0]).($index[1] ? '_unique' : '_index');
    }

    public function down(): void
    {
        // The tables first: their foreign keys name plexus_flows and plexus_versions, which stay.
        Schema::dropIfExists('plexus_firings');
        Schema::dropIfExists('plexus_listeners');

        if (Schema::hasIndex('plexus_runs', self::RUN_INDEX)) {
            Schema::table('plexus_runs', fn (Blueprint $table) => $table->dropIndex(self::RUN_INDEX));
        }
        if (Schema::hasColumn('plexus_runs', 'chain_run_id')) {
            Schema::table('plexus_runs', fn (Blueprint $table) => $table->dropColumn('chain_run_id'));
        }
    }
};
