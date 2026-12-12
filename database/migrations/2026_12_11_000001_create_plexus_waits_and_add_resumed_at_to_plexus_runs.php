<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The three columns this migration adds to plexus_runs. */
    private const RUN_COLUMNS = ['resumed_at', 'origin_run_id', 'origin_depth'];

    /** The foreign keys of plexus_waits, each with the table it names. */
    private const KEYS = ['run_id' => 'plexus_runs', 'flow_id' => 'plexus_flows'];

    /** The indexes of plexus_waits; why each is there is said where the table is made. */
    private const INDEXES = [['run_id'], ['answer', 'due_at'], ['flow_id', 'answer'], ['resumed_at', 'answer']];

    public function getConnection(): ?string
    {
        return config('plexus.connection');
    }

    public function up(): void
    {
        // Each part is asked first: MariaDB, MySQL and SQLite commit a schema change at once (MariaDB and MySQL one ALTER
        // for each column, key and index), and on PostgreSQL the record is written after the migration's transaction. So
        // a start killed in between leaves some of it there, unrecorded, and the next start runs this again and adds
        // what is missing. The columns come first and the table after them, since the code asks for the table alone
        // (Wait::migrated()) before it reads a column; a table that lacks a key or an index answers the same.

        // Added at the end of the table, where MariaDB and MySQL add a column without copying the table's rows, and
        // with no change to a column or a row there. Nothing writes the two origin_ columns before v0.5.0.
        $missing = array_values(array_filter(self::RUN_COLUMNS, fn (string $column) => ! Schema::hasColumn('plexus_runs', $column)));
        if ($missing !== []) {
            Schema::table('plexus_runs', function (Blueprint $table) use ($missing) {
                if (in_array('resumed_at', $missing, true)) {
                    // When the run was last taken on after a wait; null for a run that never waited.
                    $table->timestamp('resumed_at')->nullable();
                }
                if (in_array('origin_run_id', $missing, true)) {
                    // The run that started this one; no foreign key and no index until v0.5.0 decides them.
                    $table->unsignedBigInteger('origin_run_id')->nullable();
                }
                if (in_array('origin_depth', $missing, true)) {
                    // How many runs started one another before this one; 0 for a run nothing started.
                    $table->unsignedSmallInteger('origin_depth')->default(0);
                }
            });
        }

        if (! Schema::hasTable('plexus_waits')) {
            // One wait of a run at a node: for a person's answer until a limit, or for a time.
            Schema::create('plexus_waits', function (Blueprint $table) {
                $table->id();
                // The run that waits, and its flow; the waits go with either.
                $table->foreignId('run_id');
                $table->foreignId('flow_id');
                // The node that waits, and the sequence of its step in the run.
                $table->string('node_id');
                $table->unsignedInteger('step');
                // person or time.
                $table->string('kind', 16);
                // Which wait of the node in this run, from 1.
                $table->unsignedInteger('round');
                // What the person is shown; null for a time.
                $table->longText('shown')->nullable();
                // The limit of a person's answer, or the time waited for. Nullable: on MariaDB before 10.10 a first
                // timestamp column that is not null is given ON UPDATE CURRENT_TIMESTAMP by the server, and an answer's
                // write would then move it. The model always writes it.
                $table->timestamp('due_at')->nullable();
                // What the run held when it stopped, to go on from; null once it has gone on.
                $table->json('context')->nullable();
                // yes, no, none, passed or stopped; null while the run waits.
                $table->string('answer', 16)->nullable();
                $table->text('note')->nullable();
                // Who answered; null when no one did.
                $table->string('answered_by', 255)->nullable();
                $table->timestamp('answered_at')->nullable();
                // When the job that takes the run on was last handed to the queue, and when one took it.
                $table->timestamp('dispatched_at')->nullable();
                $table->timestamp('resumed_at')->nullable();

                $this->addKeys($table, self::KEYS);

                // A foreign key makes no index on PostgreSQL or SQLite: a run's waits, the open waits by their time,
                // and a flow's waits by their answer. The waits not taken on, by their answer, and those taken on since a
                // moment: the tick's answered half reads it, and so does the budget's count of runs taken on after a
                // wait. Measured on MariaDB 11.4, 16,000 runs and some 5,300 waits in three flows: the tick read the
                // table whole by its primary key, and reads both its indexes merged; the budget's subquery read the
                // table whole, and reads a range of it.
                $this->addIndexes($table, self::INDEXES);
            });

            return;
        }

        $there = array_column(Schema::getForeignKeys('plexus_waits'), 'columns');
        $keys = array_filter(self::KEYS, fn (string $column) => ! in_array([$column], $there, true), ARRAY_FILTER_USE_KEY);
        if ($keys !== []) {
            Schema::table('plexus_waits', fn (Blueprint $table) => $this->addKeys($table, $keys));
        }

        // Asked by name and not by columns: MariaDB and MySQL make an index of their own for a foreign key, and drop it
        // once one of ours serves the key. By the name's end, since a host may have its tables' prefix put before it.
        $names = array_column(Schema::getIndexes('plexus_waits'), 'name');
        $indexes = array_filter(self::INDEXES, fn (array $columns) => array_filter($names, fn (string $name) => str_ends_with($name, 'plexus_waits_'.implode('_', $columns).'_index')) === []);
        if ($indexes !== []) {
            Schema::table('plexus_waits', fn (Blueprint $table) => $this->addIndexes($table, $indexes));
        }
    }

    /** @param  array<string, string>  $keys  the table each column names */
    private function addKeys(Blueprint $table, array $keys): void
    {
        foreach ($keys as $column => $named) {
            $table->foreign($column)->references('id')->on($named)->cascadeOnDelete();
        }
    }

    /** @param  array<int, list<string>>  $indexes  the columns of each, named as Laravel names them */
    private function addIndexes(Blueprint $table, array $indexes): void
    {
        foreach ($indexes as $columns) {
            $table->index($columns);
        }
    }

    public function down(): void
    {
        // The table first: its foreign key names plexus_runs.
        Schema::dropIfExists('plexus_waits');

        $present = array_values(array_filter(self::RUN_COLUMNS, fn (string $column) => Schema::hasColumn('plexus_runs', $column)));
        if ($present !== []) {
            Schema::table('plexus_runs', fn (Blueprint $table) => $table->dropColumn($present));
        }
    }
};
