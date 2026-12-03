<?php

namespace App\Models\Concerns;

use App\Models\Location;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Hides merged venue tombstones (D358; M086/S05-T01).
 *
 * Registered on Location as the global scope `unmerged` so a tombstone never
 * appears in a listing by accident: every Location query — pickers, venue
 * search, the directory, the sitemap, Filament, Location::find() — excludes
 * rows whose merged_into_id is set. A reader that must see a tombstone (the
 * slug redirect, the merge service, the admin lifecycle view, the intake's
 * identity match) opts out explicitly with withoutGlobalScope('unmerged').
 *
 * The column is qualified so the predicate stays unambiguous under a join.
 *
 * @implements Scope<Location>
 */
class UnmergedScope implements Scope
{
    /**
     * @param  Builder<covariant Location>  $builder
     * @param  Location  $model
     */
    public function apply(Builder $builder, Model $model): void
    {
        $builder->whereNull($builder->qualifyColumn('merged_into_id'));
    }
}
