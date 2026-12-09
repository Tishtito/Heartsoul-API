<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImportBatch extends Model
{
    protected $fillable = [
        'type', 'school_id', 'uploaded_by', 'file_name', 'total_rows', 'success_rows',
        'failed_rows', 'errors', 'status',
    ];

    protected function casts(): array
    {
        return ['errors' => 'array'];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }
}
