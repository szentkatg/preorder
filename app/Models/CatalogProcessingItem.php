<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CatalogProcessingItem extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['before' => 'array', 'proposal' => 'array', 'evidence' => 'array', 'applied' => 'array'];
    }

    public function scopePendingCandidates(Builder $query): Builder
    {
        // Prefilter by indexed scalar fields. Validate JSON values in PHP so
        // MySQL JSON null/string comparisons behave exactly like SQLite tests.
        return $query->where(fn (Builder $query) => $query->whereIn('state', ['proposed', 'review'])
            ->orWhere(fn (Builder $query) => $query->where('kind', 'photos')->where('state', 'missing')
                ->where('product_id', '>', 0)->where('color_id', '>', 0)));
    }

    public function isApplicable(): bool
    {
        return in_array($this->state, ['proposed', 'review'], true) || $this->isUncertainPhotoWithTarget();
    }

    public function isUncertainPhotoWithTarget(): bool
    {
        $ordinal = $this->proposal['ordinal'] ?? null;

        return $this->kind === 'photos' && $this->state === 'missing'
            && $this->product_id > 0 && $this->color_id > 0
            && is_string($this->proposal['filename'] ?? null) && filled($this->proposal['filename'])
            && (is_int($ordinal) || (is_string($ordinal) && ctype_digit($ordinal)))
            && $ordinal >= 0 && $ordinal <= 999;
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(CatalogProcessingRun::class, 'run_id');
    }
}
