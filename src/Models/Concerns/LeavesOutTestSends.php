<?php

namespace Condoedge\Communications\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

/** Test sends are kept, and left out of every query that does not ask for them. */
trait LeavesOutTestSends
{
    public static function bootLeavesOutTestSends(): void
    {
        static::addGlobalScope('without-test-sends', fn (Builder $query) => $query->where($query->qualifyColumn('is_test'), 0));
    }

    public function scopeWithTestSends(Builder $query): Builder
    {
        return $query->withoutGlobalScope('without-test-sends');
    }
}
