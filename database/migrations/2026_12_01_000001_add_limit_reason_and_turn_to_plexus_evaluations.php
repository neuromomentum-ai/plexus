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
        Schema::table('plexus_evaluations', function (Blueprint $table) {
            // The most this evaluation may spend, set when it was asked for; null when it has no limit of its own.
            $table->decimal('limit_usd', 12, 6)->nullable();
            // Why an evaluation that ended without finishing its play ended, in a sentence for a person; null otherwise.
            $table->text('ended_because')->nullable();
            // A number that changes whenever the right to play the evaluation passes on: a job takes its turn by adding one,
            // and reopening an evaluation adds two, so a job queued for a turn already taken, or from before a stop, plays nothing,
            // and a job of before that never took its turn, given up by the queue, cannot close the reopened turn.
            $table->unsignedInteger('turn')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('plexus_evaluations', function (Blueprint $table) {
            $table->dropColumn(['limit_usd', 'ended_because', 'turn']);
        });
    }
};
