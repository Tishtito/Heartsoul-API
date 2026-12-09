<?php

namespace App\Models;

use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, Notifiable, SoftDeletes;

    protected $fillable = [
        'name', 'email', 'phone', 'password', 'role', 'is_active', 'must_change_password',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'role' => UserRole::class,
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    /** Schools an Admin manages. */
    public function schools(): BelongsToMany
    {
        return $this->belongsToMany(School::class, 'admin_school');
    }

    public function teacher(): HasOne
    {
        return $this->hasOne(Teacher::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === UserRole::SuperAdmin;
    }

    public function isAdmin(): bool
    {
        return $this->role === UserRole::Admin;
    }

    public function isTeacher(): bool
    {
        return $this->role === UserRole::Teacher;
    }

    /**
     * Ids of the schools this user may manage, or null when the user may manage all of them.
     *
     * @return array<int>|null
     */
    public function manageableSchoolIds(): ?array
    {
        if ($this->isSuperAdmin()) {
            return null;
        }

        if ($this->isAdmin()) {
            return $this->schools()->pluck('schools.id')->all();
        }

        return [];
    }

    public function canManageSchool(int $schoolId): bool
    {
        $ids = $this->manageableSchoolIds();

        return $ids === null || in_array($schoolId, $ids, true);
    }
}
