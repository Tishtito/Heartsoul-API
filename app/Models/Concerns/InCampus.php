<?php

namespace App\Models\Concerns;

use App\Models\Campus;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** For models with a school_id and a campus_id (null when the school has no campuses). */
trait InCampus
{
    public function campus(): BelongsTo
    {
        return $this->belongsTo(Campus::class);
    }

    /** Limit to what the user may manage: everything in their schools, plus their campuses elsewhere. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $schoolIds = $user->manageableSchoolIds();
        if ($schoolIds === null) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q
            ->whereIn($this->qualifyColumn('school_id'), $schoolIds)
            ->orWhereIn($this->qualifyColumn('campus_id'), $user->manageableCampusIds()));
    }

    /** No-op without a campus id, so it can take an optional request filter. */
    public function scopeForCampus(Builder $query, ?int $campusId): Builder
    {
        return $campusId ? $query->where($this->qualifyColumn('campus_id'), $campusId) : $query;
    }
}
