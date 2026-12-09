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
        // A run that was refused when it was asked for may now be stored, with the status refused, which the comment
        // of the first migration on the column failure denies and cannot be edited to say.
        Schema::table('plexus_runs', function (Blueprint $table) {
            // When the run was asked for; null for a run that run() made and played at once. started_at holds the same
            // time while the run waits on the queue, and the start of its play after it.
            $table->timestamp('queued_at')->nullable();
            // The key a request names itself by, so that asking twice for one key is one run. The PHP parameter is
            // $key, but a reserved word is no column name (a thread's is thread_key), so the column is request_key.
            // 191 characters keep the unique index inside the key length of older MySQL and MariaDB with utf8mb4.
            $table->string('request_key', 191)->nullable();

            // Unique in its flow, and null (a run without a key) is never equal to null, so such runs do not meet.
            $table->unique(['flow_id', 'request_key'], 'plexus_runs_flow_request_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('plexus_runs', function (Blueprint $table) {
            $table->dropUnique('plexus_runs_flow_request_key_unique');
            $table->dropColumn(['queued_at', 'request_key']);
        });
    }
};
