<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;

/**
 * One delete or rename of the library of knowledge: the base's name (the old one, of a rename), the document's when a
 * document was deleted, what was done, who did it and how (dashboard, console or code). It names what is gone, so it
 * refers to no row.
 */
class KnowledgeChange extends Model
{
    use UsesPlexusConnection;

    public const DELETE_BASE = 'delete_base';

    public const DELETE_DOCUMENT = 'delete_document';

    public const RENAME_BASE = 'rename_base';

    public const UPDATED_AT = null;

    protected $table = 'plexus_knowledge_changes';

    protected $guarded = [];
}
