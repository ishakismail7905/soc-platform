<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Client separation (FR-14) for any table with a client_id column.
 * The rule itself lives in User::accessibleClientIds(); this only applies it,
 * so there is still one visibility rule in the whole system.
 */
trait ScopedToClient
{
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $ids = $user->accessibleClientIds();

        // null = all clients (and internal rows). Otherwise whereIn also hides rows
        // with no client, and an empty list matches nothing (fail closed).
        return $ids === null ? $query : $query->whereIn($this->qualifyColumn('client_id'), $ids);
    }
}
