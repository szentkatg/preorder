<?php

namespace App\Filament\Resources\Colors\Tables;

use App\Filament\Actions\CatalogDeleteBulkAction as DeleteBulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ColorsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('product.model_code')
                    ->label('Modell'),

                TextColumn::make('code')
                    ->label('Színkód'),

                TextColumn::make('name_hu')
                    ->label('Név'),

                TextColumn::make('sort_order')
                    ->label('Sorrend'),

                IconColumn::make('active')
                    ->label('Aktív')
                    ->boolean(),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
