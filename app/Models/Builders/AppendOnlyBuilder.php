<?php

namespace App\Models\Builders;

use App\Exceptions\LedgerIsAppendOnly;
use Illuminate\Database\Eloquent\Builder;

/**
 * Blocks bulk writes such as LedgerEntry::where(...)->update(...), which never load a model.
 *
 * @template TModel of \Illuminate\Database\Eloquent\Model
 *
 * @extends Builder<TModel>
 */
class AppendOnlyBuilder extends Builder
{
    public function update(array $values): never
    {
        throw new LedgerIsAppendOnly;
    }

    public function delete(): never
    {
        throw new LedgerIsAppendOnly;
    }

    public function forceDelete(): never
    {
        throw new LedgerIsAppendOnly;
    }

    public function increment($column, $amount = 1, array $extra = []): never
    {
        throw new LedgerIsAppendOnly;
    }

    public function decrement($column, $amount = 1, array $extra = []): never
    {
        throw new LedgerIsAppendOnly;
    }

    public function upsert(array $values, $uniqueBy, $update = null): never
    {
        throw new LedgerIsAppendOnly;
    }

    public function updateOrInsert(array $attributes, $values = []): never
    {
        throw new LedgerIsAppendOnly;
    }

    public function truncate(): never
    {
        throw new LedgerIsAppendOnly;
    }
}
