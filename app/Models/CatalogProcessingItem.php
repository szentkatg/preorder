<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CatalogProcessingItem extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['before' => 'array', 'proposal' => 'array', 'evidence' => 'array', 'applied' => 'array'];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(CatalogProcessingRun::class, 'run_id');
    }
}
