<?php

namespace App\Models;

use App\Enums\LearnerStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Learner extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'school_id', 'school_class_id', 'admission_no', 'first_name', 'last_name', 'gender',
        'date_of_birth', 'status', 'left_date', 'left_reason',
    ];

    protected $appends = ['full_name'];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date:Y-m-d',
            'left_date' => 'date:Y-m-d',
            'status' => LearnerStatus::class,
        ];
    }

    public function getFullNameAttribute(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function guardians(): BelongsToMany
    {
        return $this->belongsToMany(Guardian::class)->withPivot(['relationship', 'is_primary']);
    }

    /** A learner's campus is the campus of their class. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $schoolIds = $user->manageableSchoolIds();

        return $schoolIds === null ? $query : $query->where(fn (Builder $q) => $q
            ->whereIn('learners.school_id', $schoolIds)
            ->orWhereHas('schoolClass', fn (Builder $c) => $c->whereIn('campus_id', $user->manageableCampusIds())));
    }

    public function scopeForCampus(Builder $query, ?int $campusId): Builder
    {
        return $campusId ? $query->whereHas('schoolClass', fn (Builder $c) => $c->where('campus_id', $campusId)) : $query;
    }

    public function attendanceEntries(): HasMany
    {
        return $this->hasMany(AttendanceEntry::class);
    }
}
