<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class School extends Model
{
    use SoftDeletes;

    // `code` is assigned by the system (see booted()) and is never mass-assigned.
    protected $fillable = [
        'name', 'logo_path', 'address', 'phone', 'email', 'head_teacher',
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

    protected static function booted(): void
    {
        // The column is NOT NULL UNIQUE, so insert with a placeholder, then swap in the id-based code.
        static::creating(function (School $school) {
            if (blank($school->code)) {
                $school->code = 'TMP-'.Str::ulid();
            }
        });

        static::created(function (School $school) {
            if (str_starts_with($school->code, 'TMP-')) {
                $school->code = static::codeFor($school->id);
                $school->saveQuietly();
            }
        });
    }

    /** HS-0001, HS-0002 ... from the school's id; a suffix is added if a hand-typed legacy code already holds it. */
    public static function codeFor(int $id): string
    {
        $base = sprintf('HS-%04d', $id);
        $code = $base;

        for ($n = 2; static::withTrashed()->where('code', $code)->exists(); $n++) {
            $code = "{$base}-{$n}";
        }

        return $code;
    }

    public function getLogoUrlAttribute(): ?string
    {
        return $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null;
    }

    public function curricula(): BelongsToMany
    {
        return $this->belongsToMany(Curriculum::class, 'school_curriculum');
    }

    public function campuses(): HasMany
    {
        return $this->hasMany(Campus::class)->orderBy('name');
    }

    public function hasCampuses(): bool
    {
        return $this->campuses()->exists();
    }

    /** With campuses, the school's curricula are all those its campuses follow. */
    public function syncCurriculaFromCampuses(): void
    {
        $this->curricula()->sync(
            Curriculum::whereHas('campuses', fn (Builder $q) => $q->where('school_id', $this->id))->pluck('id')
        );
    }

    public function levels(): BelongsToMany
    {
        return $this->belongsToMany(Level::class, 'school_level')->orderBy('levels.sort_order');
    }

    public function admins(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'admin_school');
    }

    public function classes(): HasMany
    {
        return $this->hasMany(SchoolClass::class);
    }

    /** Classes of this school the user may see, optionally at one campus. */
    public function classesFor(User $user, ?int $campusId = null): HasMany
    {
        return $this->classes()->visibleTo($user)->forCampus($campusId);
    }

    public function teachers(): HasMany
    {
        return $this->hasMany(Teacher::class);
    }

    public function learners(): HasMany
    {
        return $this->hasMany(Learner::class);
    }

    /** Limit a query to the schools the given user may manage, wholly or through a campus. */
    public function scopeManageableBy(Builder $query, User $user): Builder
    {
        $ids = $user->manageableSchoolIds();

        return $ids === null ? $query : $query->where(fn (Builder $q) => $q
            ->whereIn('schools.id', $ids)
            ->orWhereHas('campuses', fn (Builder $c) => $c->whereIn('campuses.id', $user->manageableCampusIds())));
    }
}
