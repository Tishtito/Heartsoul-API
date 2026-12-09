<?php

namespace App\Models;

use App\Enums\AttendanceStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceEntry extends Model
{
    protected $fillable = ['register_id', 'learner_id', 'status', 'reason'];

    protected function casts(): array
    {
        return ['status' => AttendanceStatus::class];
    }

    public function register(): BelongsTo
    {
        return $this->belongsTo(Register::class);
    }

    public function learner(): BelongsTo
    {
        return $this->belongsTo(Learner::class);
    }
}
