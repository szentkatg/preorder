<?php

namespace App\Models\Concerns;

use App\Services\CatalogDeletionService;
use Illuminate\Database\Eloquent\Model;

trait GuardsCatalogDeletion
{
    public static function bootGuardsCatalogDeletion(): void
    {
        static::deleting(fn (Model $record) => app(CatalogDeletionService::class)->assertCanDelete($record));
    }
}
