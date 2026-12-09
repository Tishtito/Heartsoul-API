<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Holiday extends Model
{
    protected $fillable = ['date', 'name', 'school_id'];

    protected function casts(): array
    {
        return ['date' => 'date:Y-m-d'];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }
}
