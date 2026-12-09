<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class School extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name', 'code', 'logo_path', 'address', 'phone', 'email', 'head_teacher',
        'backfill_limit_days', 'is_active',
    ];

    protected $appends = ['logo_url'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'backfill_limit_days' => 'integer',
        ];
    }

    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null;
    }

    public function curricula(): BelongsToMany
    {
        return $this->belongsToMany(Curriculum::class, 'school_curriculum');
    }

    public function levels(): BelongsToMany
    {
        return $this->belongsToMany(Level::class, 'school_level');
    }

    public function admins(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'admin_school');
    }

    public function classes(): HasMany
    {
        return $this->hasMany(SchoolClass::class);
    }

    public function teachers(): HasMany
    {
        return $this->hasMany(Teacher::class);
    }

    public function learners(): HasMany
    {
        return $this->hasMany(Learner::class);
    }

    /** Limit a query to the schools the given user may manage. */
    public function scopeManageableBy(Builder $query, User $user): Builder
    {
        $ids = $user->manageableSchoolIds();

        return $ids === null ? $query : $query->whereIn('schools.id', $ids);
    }
}
