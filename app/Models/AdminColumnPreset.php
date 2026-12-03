<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdminColumnPreset extends Model
{
    protected $fillable = ['user_id', 'table_key', 'name', 'name_key', 'notes', 'settings'];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'settings' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
