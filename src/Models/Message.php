<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;

class Message extends Model
{
    use KeepsJson;
    use UsesPlexusConnection;

    /**
     * Where a message holds an object: each tool call's `arguments`, so an empty one is stored as {} and not []. `tool_calls` itself is
     * a list and stays [] when empty, and nothing is declared inside the arguments, which a model wrote.
     */
    public const JSON_MAPS = ['tool_calls' => ['*.arguments']];

    protected $table = 'plexus_messages';

    protected $guarded = [];

    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }

    protected function casts(): array
    {
        return ['tool_calls' => 'array'];
    }
}
