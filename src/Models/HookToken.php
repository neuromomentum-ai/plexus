<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;

/** A token of a flow's webhook: only the SHA-256 of it and its last four characters are kept, never the token. */
class HookToken extends Model
{
    use UsesPlexusConnection;

    public $timestamps = false;

    protected $table = 'plexus_hook_tokens';

    protected $guarded = [];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'last_used_at' => 'datetime'];
    }

    public function flow(): BelongsTo
    {
        return $this->belongsTo(Flow::class);
    }
}
