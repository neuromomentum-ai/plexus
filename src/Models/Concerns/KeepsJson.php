<?php

namespace NeuroMomentum\Plexus\Models\Concerns;

use NeuroMomentum\Plexus\Support\Json;

/**
 * Changes only how a model's `array` and `json` columns are encoded; decoding stays as Eloquent has it, so a reader, the
 * dirty check and every hash see what they saw. A whole float keeps its fraction (1.0 is stored 1.0, not 1), and an empty
 * array is stored as an object at each position the model declares as a map:
 *
 *     protected const JSON_MAPS = ['settings' => ['$', 'budget', 'limits.*']];
 *
 * By default every column cast `array` or `json` is kept; a model that keeps only some names them in keptJsonColumns(), and
 * the others are left to Eloquent whatever their cast.
 *
 * A path is dot-separated, "$" is the column's own value and "*" is any one key or list index (see Json::objectsAt()). A
 * column with no entry, and a model with no constant, get the zero fraction only (unless the model says the column keeps
 * no fraction). A key that contains a dot, or is literally "*" or "$", cannot be addressed by a path. Every other cast
 * (collection, object, encrypted, a cast class) is left to Eloquent.
 *
 * A model may keep a column's maps and not its fractions, by answering keepsZeroFraction() with false for it: the
 * column then stores a whole float as an integer, as Eloquent does. A version does so for the four columns its hash
 * covers: the hash does not see a number's type, a condition does, and an export prints 1, so a 1.0 kept there could
 * let two versions of one hash route differently.
 *
 * Only an array given to the attribute is walked. A Collection, Arrayable, ArrayObject or JsonSerializable value, given
 * to the attribute or nested in an array, is encoded as it is: it keeps its zero fraction where the column keeps one, but an empty array inside it
 * stays [] at a declared map. A write that skips casts (Model::insert(), upsert(), a query builder update()) is not
 * changed at all.
 *
 * What is stored depends on the database. MariaDB (longtext), SQLite and PostgreSQL store the text as encoded. MySQL's
 * native JSON type compares 2 and 2.0 as equal, and MySQL writes a row only when a value in it changes. Measured on
 * MySQL 8.4: a save that only changes an int to a float, or a float to an int, changes no row and leaves the stored
 * number with its old type, in a column that holds an object (a flow's settings or cases) and in one that holds the
 * number itself (an option's value) alike, unless another value of the row changes in the same save: another value of
 * that column, another column (an option's `via` or `actor`), or `updated_at`, which a save with timestamps writes and
 * which differs from the stored one in a later second. So a zero fraction is stored there by such a save in a later
 * second, and not by one in the second the row's `updated_at` holds, nor by one that keeps the row's date (the
 * dashboard's save of a version's layout). Where the model sees an unstored flip as dirty, as a flow does for its
 * settings, each save of it from a freshly read model fires the model's events again (a flow records another history
 * row and asks the host's checks again) until the row is written; a flow's cases record a change only when their hash
 * moves. A difference of {} against [] alone is never sent, on any database: both decode to [] and the model is not
 * dirty.
 */
trait KeepsJson
{
    /** The column an arrow-form write is filling, while it is being filled. */
    private ?string $keptJsonColumn = null;

    protected function castAttributeAsJson($key, $value)
    {
        if ($this->keepsJson($key)) {
            $value = Json::objectsAt($value, $this->jsonMapsOf($key));
        }

        return parent::castAttributeAsJson($key, $value);
    }

    /**
     * Laravel 12 encodes the arrow form ("column->path") without castAttributeAsJson(), so the column being filled is
     * noted here and asJson() writes its declared maps as objects, as it does for a whole value.
     */
    public function fillJsonAttribute($key, $value)
    {
        $column = explode('->', $key, 2)[0];
        $previous = $this->keptJsonColumn;
        $this->keptJsonColumn = $this->keepsJson($column) ? $column : null;
        try {
            return parent::fillJsonAttribute($key, $value);
        } finally {
            $this->keptJsonColumn = $previous;
        }
    }

    protected function asJson($value, $flags = 0)
    {
        if ($this->keptJsonColumn !== null) {
            $value = Json::objectsAt($value, $this->jsonMapsOf($this->keptJsonColumn));
        }

        return parent::asJson($value, $flags);
    }

    protected function getJsonCastFlags($key)
    {
        $flags = parent::getJsonCastFlags($key);

        return $this->keepsJson($key) && $this->keepsZeroFraction($key) ? $flags | JSON_PRESERVE_ZERO_FRACTION : $flags;
    }

    /**
     * Whether a kept column stores a whole float with its fraction. True for every column; a model overrides it to keep
     * a column's maps and not its fractions.
     */
    protected function keepsZeroFraction(string $key): bool
    {
        return true;
    }

    /** Whether the column is cast as `array` or `json`, the only two this trait changes, and is one the model keeps. */
    private function keepsJson(string $key): bool
    {
        $kept = $this->keptJsonColumns();

        return $this->hasCast($key, ['array', 'json', 'json:unicode']) && ($kept === null || in_array($key, $kept, true));
    }

    /**
     * The columns this trait changes: null for every column cast `array` or `json`, or a list when a model keeps only
     * some of them and leaves the rest as Eloquent has them. A model overrides it to name them.
     *
     * @return list<string>|null
     */
    protected function keptJsonColumns(): ?array
    {
        return null;
    }

    /** @return list<string> The paths of the column that are maps. */
    protected function jsonMapsOf(string $key): array
    {
        return defined('static::JSON_MAPS') ? (static::JSON_MAPS[$key] ?? []) : [];
    }
}
