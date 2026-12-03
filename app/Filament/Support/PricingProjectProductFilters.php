<?php

namespace App\Filament\Support;

use App\Models\ItemMainGroup;
use App\Models\Season;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Group;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class PricingProjectProductFilters
{
    public static function configure(Table $table): Table
    {
        $filters = [
            SelectFilter::make('season_id')->label('Szezon')
                ->relationship('season', 'code')->multiple()->searchable(['code', 'name'])->preload()
                ->getOptionLabelFromRecordUsing(fn (Season $record) => $record->code.' - '.$record->name),
            SelectFilter::make('item_main_group_id')->label('Főcsoport (kód és név)')
                ->relationship('itemMainGroup', 'code')->multiple()->searchable(['code', 'name'])->preload()
                ->getOptionLabelFromRecordUsing(fn (ItemMainGroup $record) => $record->codeAndName()),
            SelectFilter::make('brand_id')->label('Márka')
                ->relationship('brand', 'code')->multiple()->searchable()->preload()
                ->getOptionLabelFromRecordUsing(fn ($record) => $record->translate('name') ?: $record->code),
            SelectFilter::make('order_sheet_type_id')->label('Rendelőlap típusa')
                ->relationship('orderSheetType', 'code')->multiple()->searchable()->preload()
                ->getOptionLabelFromRecordUsing(fn ($record) => $record->translate('name') ?: $record->code),
            SelectFilter::make('exclusivity')->label('Exkluzivitás')->multiple()->searchable()->preload()
                ->options(fn (Table $table) => (clone $table->getQuery())
                    ->reorder()->whereNotNull('products.exclusivity')->where('products.exclusivity', '!=', '')
                    ->distinct()->orderBy('products.exclusivity')->pluck('products.exclusivity', 'products.exclusivity')->all()),
        ];

        foreach ($filters as $filter) {
            $filter->modifyFormFieldUsing(fn (Select $field) => $field->inlineLabel());
        }

        return $table->pushFilters($filters)->filtersFormColumns(1)->filtersFormWidth('2xl')
            ->filtersFormSchema(fn (array $filters) => [Group::make(array_values($filters))
                ->extraAttributes(['class' => 'pricing-project-product-filters'])]);
    }
}
