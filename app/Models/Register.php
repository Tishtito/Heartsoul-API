<?php

namespace App\Models;

use App\Enums\RegisterStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The attendance list of one class on one school day. */
class Register extends Model
{
    protected $fillable = [
        'school_class_id', 'date', 'status', 'signed_by', 'signed_at',
        'unlocked_by', 'unlocked_at', 'unlock_reason',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'status' => RegisterStatus::class,
            'signed_at' => 'datetime',
            'unlocked_at' => 'datetime',
        ];
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(AttendanceEntry::class);
    }

    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }

    public function isSigned(): bool
    {
        return $this->status === RegisterStatus::Signed;
    }
}
