<?php

namespace NeuroMomentum\Plexus\Models\Concerns;

use NeuroMomentum\Plexus\Support\Json;

/**
 * Changes only how a model's `array` and `json` columns are encoded; decoding stays as Eloquent has it. A whole float
 * keeps its fraction (1.0 is stored 1.0), and an empty array is stored as an object at each path the model declares
 * as a map, "$" being the column's own value and "*" any one key or list index (see Json::objectsAt()):
 *
 *     protected const JSON_MAPS = ['settings' => ['$', 'budget', 'limits.*']];
 *
 * keptJsonColumns() may name only some columns; keepsZeroFraction() answering false keeps a column's maps but not its
 * fractions (a version's hashed columns: the hash does not see a number's type). Only a plain array is walked, and a
 * write that skips casts (insert(), upsert(), a builder update()) is not changed. MySQL's JSON type compares 2 and
 * 2.0 as equal and writes a row only when a value changes, so a flip of int and float alone is not stored until
 * another value of the row changes; where the model sees that flip as dirty, its events fire on each save until then.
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
