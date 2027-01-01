<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One site of a school, e.g. Karen Campus of Kianda School. Learners belong to it through their class. */
class Campus extends Model
{
    protected $table = 'campuses';

    protected $fillable = ['school_id', 'name', 'address', 'phone', 'email', 'head_teacher'];

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function curricula(): BelongsToMany
    {
        return $this->belongsToMany(Curriculum::class, 'campus_curriculum');
    }

    public function classes(): HasMany
    {
        return $this->hasMany(SchoolClass::class);
    }

    public function teachers(): HasMany
    {
        return $this->hasMany(Teacher::class);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $schoolIds = $user->manageableSchoolIds();

        return $schoolIds === null ? $query : $query->where(fn (Builder $q) => $q
            ->whereIn('campuses.school_id', $schoolIds)
            ->orWhereIn('campuses.id', $user->manageableCampusIds()));
    }
}
