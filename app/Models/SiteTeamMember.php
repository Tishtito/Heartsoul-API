<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/** A person on the website's Team page. */
class SiteTeamMember extends Model
{
    protected $fillable = ['name', 'role', 'bio', 'photo_path', 'sort_order', 'is_active'];

    protected $appends = ['photo_url'];

    protected $hidden = ['photo_path', 'created_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function getPhotoUrlAttribute(): ?string
    {
        return $this->photo_path ? Storage::disk('public')->url($this->photo_path) : null;
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    /** The shape the public website gets. */
    public function toPublicArray(): array
    {
        return $this->only(['id', 'name', 'role', 'bio', 'photo_url']);
    }
}
