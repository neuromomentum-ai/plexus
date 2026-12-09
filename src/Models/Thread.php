<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;

class Thread extends Model
{
    use HasUuids, KeepsJson, UsesPlexusConnection;

    /**
     * Where a thread holds an object: its `meta`, so an empty one is stored as {} and not []. Nothing is declared inside it: it is
     * the host's, and a list nested in it stays [].
     */
    public const JSON_MAPS = ['meta' => ['$']];

    protected $table = 'plexus_threads';

    protected $guarded = [];

    public function flow(): BelongsTo
    {
        return $this->belongsTo(Flow::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class)->orderBy('id');
    }

    /** The runs made on the thread, in the order they began; a run's thread is cleared when the thread goes. */
    public function runs(): HasMany
    {
        return $this->hasMany(Run::class)->orderBy('id');
    }

    /** What the thread holds besides its runs: refused turns and the host's own entries, in the order written. */
    public function entries(): HasMany
    {
        return $this->hasMany(ThreadEntry::class)->orderBy('id');
    }

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }
}
