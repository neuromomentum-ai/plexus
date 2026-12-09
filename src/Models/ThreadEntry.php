<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;

/**
 * One entry of a thread besides its runs: a turn the fences refused (kind `refused`), or one the host added of its
 * own (Plexus::entry()). It holds what was asked and answered, its data as an object (null for none), and the
 * thread's newest run when it was written (`after_run_id`, null before the first). It is never sent to a model by
 * the package.
 */
class ThreadEntry extends Model
{
    use KeepsJson;
    use UsesPlexusConnection;

    /**
     * Where an entry holds an object: its `data`, so an empty one is stored as {} and not []. Nothing is declared inside it: it is the
     * host's, and a list nested in it stays [].
     */
    public const JSON_MAPS = ['data' => ['$']];

    public const UPDATED_AT = null;

    protected $table = 'plexus_thread_entries';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['data' => 'array', 'after_run_id' => 'integer'];
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }
}
