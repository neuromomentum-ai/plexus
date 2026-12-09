<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;

/** A document of a knowledge base of the library; addressed by its id, never by its name. */
class KnowledgeDocument extends Model
{
    use UsesPlexusConnection;

    protected $table = 'plexus_knowledge_documents';

    protected $guarded = [];

    /** @return BelongsTo<KnowledgeBase, $this> */
    public function base(): BelongsTo
    {
        return $this->belongsTo(KnowledgeBase::class, 'base_id');
    }
}
