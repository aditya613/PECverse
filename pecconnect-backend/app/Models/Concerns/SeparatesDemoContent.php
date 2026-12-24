<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Keeps content posted by the reviewer account and its demo classmates apart from students' content.
 */
trait SeparatesDemoContent
{
    /**
     * The reviewer sees only demo content; everyone else sees only real content.
     */
    public function scopeVisibleTo(Builder $query, User $viewer): void
    {
        $filter = $viewer->isReviewer() ? 'whereIn' : 'whereNotIn';

        $query->{$filter}($query->qualifyColumn('user_id'), User::demo()->select('id'));
    }
}
