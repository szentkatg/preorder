<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CatalogProcessingRun extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['settings' => 'array', 'summary' => 'array', 'started_at' => 'datetime',
            'finished_at' => 'datetime', 'applied_at' => 'datetime'];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(CatalogProcessingBatch::class, 'batch_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(CatalogProcessingItem::class, 'run_id');
    }
}
