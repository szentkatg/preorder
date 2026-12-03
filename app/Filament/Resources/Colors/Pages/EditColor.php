<?php

namespace App\Filament\Resources\Colors\Pages;

use App\Filament\Actions\CatalogDeleteAction as DeleteAction;
use App\Filament\Resources\Colors\ColorResource;
use Filament\Resources\Pages\EditRecord;

class EditColor extends EditRecord
{
    protected static string $resource = ColorResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
