<?php

namespace App\Filament\Resources\Orders\Tables;

use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Tables\Actions\CompactOrderEditAction;
use App\Filament\Resources\Orders\Tables\Actions\CompactOrderViewAction;
use App\Models\Order;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class OrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withAdminTotals())
            // Both actions have dedicated pages: do not discover a modal action
            // and clone/resolve its URL again for each rendered row.
            ->recordAction(null)
            ->recordUrl(fn (Order $record): ?string => self::recordUrl($record))
            ->columns([
                TextColumn::make('id')
                    ->label('#')
                    ->sortable(),

                TextColumn::make('reference_number')
                    ->label('Hivatkozási szám')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('season.name')
                    ->label('Szezon')
                    ->sortable(),

                TextColumn::make('partner.name')
                    ->label('Partner')
                    ->searchable(),

                TextColumn::make('partnerAddress.name')
                    ->label('Cím / bolt')
                    ->searchable(),

                TextColumn::make('brand.name')
                    ->label('Márka'),

                TextColumn::make('orderSheetType.name')
                    ->label('Rendelőlap'),

                TextColumn::make('orderType.code')
                    ->label('Rendeléstípus')
                    ->description(fn ($record): ?string => $record->orderType?->name)
                    ->searchable()
                    ->sortable(),

                TextColumn::make('sordid')
                    ->label('ERP rendelésazonosító')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('priceList.code')
                    ->label('Árlista'),

                TextColumn::make('currency.code')
                    ->label('Pénznem'),

                TextColumn::make('total_ordered_units')
                    ->label('Rendelt egység')
                    ->numeric(),

                TextColumn::make('total_effective_quantity')
                    ->label('Tényleges db')
                    ->numeric(),

                TextColumn::make('total_value')
                    ->label('Érték')
                    ->numeric(2),

                TextColumn::make('status')
                    ->label('Státusz')->formatStateUsing(fn ($record) => $record->statusLabel()),

                TextColumn::make('submitted_at')
                    ->label('Beküldve')
                    ->dateTime(),
            ])
            ->defaultPaginationPageOption(100)
            ->paginationPageOptions([50, 100, 250, 500, 'all'])
            ->filters([
                SelectFilter::make('season')
                    ->label('Szezon')
                    ->relationship('season', 'name'),

                SelectFilter::make('brand')
                    ->label('Márka')
                    ->relationship('brand', 'name'),

                SelectFilter::make('orderSheetType')
                    ->label('Rendelőlap')
                    ->relationship('orderSheetType', 'name'),

                SelectFilter::make('orderType')
                    ->label('Rendeléstípus')
                    ->relationship('orderType', 'name'),

                SelectFilter::make('status')
                    ->label('Státusz')
                    ->options([
                        'editing' => 'Kitöltés alatt',
                        'draft' => 'Piszkozat',
                        'submitted' => 'Beküldve',
                        'loaded' => 'Betöltve',
                    ]),
            ])
            ->recordActions([
                CompactOrderViewAction::make(),
                CompactOrderEditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    private static function recordUrl(Order $record): ?string
    {
        foreach (['view', 'edit'] as $page) {
            if (OrderResource::{'can'.ucfirst($page)}($record)) {
                return OrderResource::getUrl($page, ['record' => $record]);
            }
        }

        return null;
    }
}
