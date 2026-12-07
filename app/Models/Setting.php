<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One system setting. Read and changed only through App\Support\Settings. */
class Setting extends Model
{
    protected $fillable = [];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}
