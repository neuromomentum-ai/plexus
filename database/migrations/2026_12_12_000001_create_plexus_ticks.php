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
        // unrecorded, on the first three maybe without its unique name, and the next start runs this again.
        if (! Schema::hasTable('plexus_ticks')) {
            // One row for each command that records when it last started; plexus:schedule is the only one that does.
            Schema::create('plexus_ticks', function (Blueprint $table) {
                $table->id();
                $table->string('name', 32);
                // In UTC, which has no repeated or missing hour. A dateTime is no timestamp: no server gives it
                // ON UPDATE CURRENT_TIMESTAMP, and none converts it by its session zone.
                $table->dateTime('ran_at');
            });
        }

        if (! Schema::hasIndex('plexus_ticks', ['name'], 'unique')) {
            // Without it ticks may have added rows, and two of one name refuse it. The next tick writes the one row.
            Schema::getConnection()->table('plexus_ticks')->delete();
            Schema::table('plexus_ticks', fn (Blueprint $table) => $table->unique('name'));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('plexus_ticks');
    }
};
