<?php

namespace App\Models;

use App\Enums\LearnerStatus;
use App\Models\Concerns\InCampus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A class (grade + stream) in a school. Named SchoolClass because "Class" is reserved in PHP. */
class SchoolClass extends Model
{
    use InCampus, SoftDeletes;

    protected $fillable = ['school_id', 'campus_id', 'grade_id', 'stream', 'academic_year_id', 'class_teacher_id', 'is_active'];

    protected $appends = ['name'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** Display name, e.g. "Grade 4 Blue". */
    public function getNameAttribute(): string
    {
        $grade = $this->relationLoaded('grade') ? $this->grade : $this->grade()->first();

        return trim(($grade?->name ?? '').' '.($this->stream ?? ''));
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function grade(): BelongsTo
    {
        return $this->belongsTo(Grade::class);
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function classTeacher(): BelongsTo
    {
        return $this->belongsTo(Teacher::class, 'class_teacher_id');
    }

    public function learners(): HasMany
    {
        return $this->hasMany(Learner::class);
    }

    public function activeLearners(): HasMany
    {
        return $this->learners()->where('status', LearnerStatus::Active->value)
            ->orderBy('first_name')->orderBy('last_name');
    }

    public function registers(): HasMany
    {
        return $this->hasMany(Register::class);
    }

    public function teacherHistory(): HasMany
    {
        return $this->hasMany(ClassTeacherAssignment::class);
    }
}
