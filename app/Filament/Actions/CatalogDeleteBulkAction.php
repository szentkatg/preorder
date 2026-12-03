<?php

namespace App\Filament\Actions;

use App\Services\CatalogDeletionService;
use DomainException;
use Filament\Actions\DeleteBulkAction;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

class CatalogDeleteBulkAction extends DeleteBulkAction
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->modalDescription(__('catalog.delete_batch_hint'));
        $this->using(function (Collection|LazyCollection $records): void {
            try {
                $count = app(CatalogDeletionService::class)->delete($records);
                $this->reportBulkProcessingSuccessfulRecordsCount($count);
            } catch (DomainException $exception) {
                Notification::make()->danger()->title(__('catalog.delete_blocked'))->body($exception->getMessage())->send();
                $this->halt();
            }
        });
    }
}
