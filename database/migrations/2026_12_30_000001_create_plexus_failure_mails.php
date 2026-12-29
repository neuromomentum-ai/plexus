<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('plexus.connection');
    }

    public function up(): void
    {
        // Each part is asked first: MariaDB, MySQL and SQLite commit a schema change at once, and on PostgreSQL the
        // record is written after the migration's transaction. So a start killed in between leaves the table there,
        // unrecorded, on the first three maybe without its unique flow, and the next start runs this again.
        if (! Schema::hasTable('plexus_failure_mails')) {
            // One row for a flow: its hour of mails about failed runs.
            Schema::create('plexus_failure_mails', function (Blueprint $table) {
                $table->id();
                // Whose hour it is. No foreign key: its insert would lock the flow's row, which admits runs.
                $table->unsignedBigInteger('flow_id');
                // The run the first mail was about, and when that run failed.
                $table->unsignedBigInteger('run_id')->nullable();
                // The times are in UTC. A dateTime is converted by no server's session zone.
                $table->dateTime('failed_at')->nullable();
                // When the hour began.
                $table->dateTime('opened_at')->nullable();
                // The numbers of the runs that failed in the hour since, a list; null for none.
                $table->json('held')->nullable();
            });
        }

        if (! Schema::hasIndex('plexus_failure_mails', ['flow_id'], 'unique')) {
            // Without it a flow may have more than one row, which refuse it. The flow's next failure writes the one.
            Schema::getConnection()->table('plexus_failure_mails')->delete();
            Schema::table('plexus_failure_mails', fn (Blueprint $table) => $table->unique('flow_id'));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('plexus_failure_mails');
    }
};
