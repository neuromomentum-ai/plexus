<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;

/** A knowledge base of the library saved in the dashboard; Knowledge\KnowledgeLibrary is the only one that writes it. */
class KnowledgeBase extends Model
{
    use UsesPlexusConnection;

    protected $table = 'plexus_knowledge_bases';

    protected $guarded = [];

    /** @return HasMany<KnowledgeDocument, $this> in the order a model reads them in */
    public function documents(): HasMany
    {
        return $this->hasMany(KnowledgeDocument::class, 'base_id')->orderBy('position')->orderBy('id');
    }
}
