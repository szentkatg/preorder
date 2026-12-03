<?php

namespace App\Filament\Actions;

use App\Services\CatalogDeletionService;
use DomainException;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;

class CatalogDeleteAction extends DeleteAction
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->using(function (Model $record): bool {
            try {
                return app(CatalogDeletionService::class)->delete([$record]) === 1;
            } catch (DomainException $exception) {
                Notification::make()->danger()->title(__('catalog.delete_blocked'))->body($exception->getMessage())->send();
                $this->halt();
            }
        });
    }
}
