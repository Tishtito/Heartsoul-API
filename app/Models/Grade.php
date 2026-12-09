<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Grade extends Model
{
    protected $fillable = ['curriculum_id', 'level_id', 'school_id', 'name', 'sort_order', 'is_custom'];

    protected function casts(): array
    {
        return ['is_custom' => 'boolean'];
    }

    public function curriculum(): BelongsTo
    {
        return $this->belongsTo(Curriculum::class);
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }

    /** Preset grades plus the custom grades of one school. */
    public function scopeAvailableTo(Builder $query, ?int $schoolId): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('school_id')
            ->when($schoolId, fn (Builder $q) => $q->orWhere('school_id', $schoolId)));
    }
}
