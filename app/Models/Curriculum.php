<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Curriculum extends Model
{
    protected $table = 'curricula';

    protected $fillable = ['name'];

    public function grades(): HasMany
    {
        return $this->hasMany(Grade::class);
    }
}
