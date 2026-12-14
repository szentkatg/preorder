<?php

namespace App\Filament\Pages;

use App\Filament\Support\Actions\UpdateAddressBrandsFromPoolAction;
use App\Filament\Support\Actions\UpdateAddressOrderTypesFromPoolAction;
use App\Filament\Support\Actions\UpdatePartnerPoolSalesRepresentativesAction;
use App\Filament\Support\AdminResourceTable;
use App\Filament\Support\Concerns\HasPricingColumnPreferences;
use App\Models\Brand;
use App\Models\Currency;
use App\Models\Language;
use App\Models\OrderSheetType;
use App\Models\OrderType;
use App\Models\Partner;
use App\Models\PartnerAddress;
use App\Models\PartnerPool;
use App\Models\PartnerPoolSyncState;
use App\Models\PartnerUser;
use App\Models\PriceList;
use App\Models\Supplier;
use App\Services\Imports\PartnerPoolImporter;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\RecordActionsPosition;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

class ErpPartnerPool extends Page implements HasTable
{
    use HasPageShield;
    use HasPricingColumnPreferences, InteractsWithTable {
        HasPricingColumnPreferences::loadTableColumnsFromSession insteadof InteractsWithTable;
        HasPricingColumnPreferences::persistTableColumns insteadof InteractsWithTable;
        HasPricingColumnPreferences::persistHasReorderedTableColumns insteadof InteractsWithTable;
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cloud-arrow-down';

    protected static string|\UnitEnum|null $navigationGroup = 'Törzsadatok';

    protected static ?string $title = 'ERP-partnerpool';

    protected static ?int $navigationSort = 9;

    protected string $view = 'filament.pages.erp-partner-pool';

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->pricingColumnWidths = $this->loadPricingColumnWidths();
    }

    protected function pricingPreferencePrefix(): string
    {
        return 'erp_partner_pool';
    }

    #[Computed]
    public function syncState(): ?PartnerPoolSyncState
    {
        return PartnerPoolSyncState::find(1);
    }

    public function table(Table $table): Table
    {
        $table->query(PartnerPool::currentSnapshot()->withSalesRepresentativeName()->with(['customer' => fn ($query) => $query->withCount('users'), 'supplier']))
            ->columns([
                TextColumn::make('erp_partner_code')->label('ERP partnerkód')->searchable()->sortable(),
                TextColumn::make('partner_name')->label('Partner')->searchable()->sortable(),
                TextColumn::make('short_name')->label('Rövid név')->searchable()->sortable(),
                TextColumn::make('partner_type')->label('Típus')->badge()
                    ->formatStateUsing(fn (string $state): string => ['customer' => 'Vevő', 'supplier' => 'Beszállító', 'both' => 'Mindkettő'][$state] ?? $state),
                TextColumn::make('addrid')->label('Címkód')->searchable()->sortable(),
                TextColumn::make('address_name')->label('Cím neve')->searchable()->sortable(),
                TextColumn::make('address_type')->label('ERP címtípus')->placeholder('Nincs megadva'),
                TextColumn::make('country')->label('ERP ország')->sortable(),
                TextColumn::make('zip')->label('Irányítószám')->sortable(),
                TextColumn::make('city')->label('Város')->searchable()->sortable(),
                TextColumn::make('street')->label('Utca')->searchable()->sortable(),
                TextColumn::make('contact_name')->label('Kapcsolattartó')->searchable()->sortable(),
                TextColumn::make('address_email')->label('Cím e-mail')->searchable()->sortable(),
                TextColumn::make('address_phone')->label('Cím telefon')->searchable()->sortable(),
                TextColumn::make('partner_email')->label('Partner e-mail')->searchable()->sortable(),
                TextColumn::make('partner_phone')->label('Partner telefon')->searchable()->sortable(),
                TextColumn::make('sales_rep_erp_partner_code')->label('Képviselő ERP-kód')->searchable()->sortable(),
                TextColumn::make('sales_representative_name')->label('Képviselő neve')->placeholder('—'),
                TextColumn::make('price_list_code')->label('Javasolt árlista')->placeholder('Nincs megadva'),
                TextColumn::make('currency_code')->label('Javasolt pénznem')->placeholder('Nincs megadva'),
                TextColumn::make('language_code')->label('Javasolt nyelv')->placeholder('Nincs megadva'),
                TextColumn::make('brand_codes')->label('Javasolt márkák')->placeholder('Nincs megadva'),
                TextColumn::make('order_sheet_type_codes')->label('Javasolt rendelőlaptípusok')->placeholder('Nincs megadva'),
                TextColumn::make('order_type_codes')->label('Javasolt rendeléstípusok')->placeholder('Nincs megadva'),
                IconColumn::make('is_default')->label('Alapcím')->boolean()->sortable(),
                IconColumn::make('partner_active')->label('Partner aktív')->boolean()->sortable(),
                IconColumn::make('address_active')->label('Cím aktív')->boolean()->sortable(),
                TextColumn::make('customer.name')->label('Vevőtörzsben')->placeholder('Még nincs'),
                TextColumn::make('supplier.name')->label('Beszállítótörzsben')->placeholder('Még nincs'),
            ])
            ->filters([
                SelectFilter::make('partner_type')->label('Partnertípus')->multiple()
                    ->options(['customer' => 'Vevő', 'supplier' => 'Beszállító', 'both' => 'Mindkettő']),
                SelectFilter::make('sales_rep_erp_partner_code')->label('Területi képviselő')->multiple()->searchable()
                    ->options(fn (): array => PartnerPool::currentSnapshot()
                        ->select('sales_rep_erp_partner_code')
                        ->selectSub(PartnerPool::salesRepresentativeNameQuery(), 'sales_representative_name')
                        ->whereNotNull('sales_rep_erp_partner_code')->whereRaw("TRIM(sales_rep_erp_partner_code) <> ''")
                        ->distinct()->orderBy('sales_rep_erp_partner_code')->get()
                        ->mapWithKeys(fn (PartnerPool $row): array => [$row->sales_rep_erp_partner_code => $row->sales_rep_erp_partner_code
                            .(filled($row->sales_representative_name) ? ' — '.$row->sales_representative_name : '')])->all()),
                TernaryFilter::make('in_customer_master')->label('Vevőtörzsben')->placeholder('Mindegy')
                    ->trueLabel('Már szerepel')->falseLabel('Még nincs')
                    ->queries(true: fn (Builder $query): Builder => $query->whereHas('customer'),
                        false: fn (Builder $query): Builder => $query->whereDoesntHave('customer')),
                TernaryFilter::make('in_supplier_master')->label('Beszállítótörzsben')->placeholder('Mindegy')
                    ->trueLabel('Már szerepel')->falseLabel('Még nincs')
                    ->queries(true: fn (Builder $query): Builder => $query->whereHas('supplier'),
                        false: fn (Builder $query): Builder => $query->whereDoesntHave('supplier')),
                TernaryFilter::make('is_default')->label('Alapértelmezett cím'),
                TernaryFilter::make('partner_active')->label('Partner aktív'),
                TernaryFilter::make('address_active')->label('Cím aktív'),
            ])
            ->recordActions([$this->importAction()])
            ->recordActionsPosition(RecordActionsPosition::BeforeColumns)
            ->recordActionsColumnLabel('Átvétel')
            ->toolbarActions([BulkActionGroup::make([
                UpdatePartnerPoolSalesRepresentativesAction::make(),
                UpdateAddressOrderTypesFromPoolAction::make(fromPool: true),
                UpdateAddressBrandsFromPoolAction::make(),
            ])])
            ->reorderableColumns()
            ->headerActions([Action::make('refreshPool')->label('Lista frissítése')->icon('heroicon-o-arrow-path')
                ->action(function (): void {
                    abort_unless(static::canAccess(), 403);
                    unset($this->syncState);
                    AdminResourceTable::refreshPreservingState($this);
                })])
            ->defaultSort('erp_partner_code')->defaultPaginationPageOption(100)
            ->paginationPageOptions([50, 100, 250, 500]);

        AdminResourceTable::configure($table, PartnerPool::class, false);
        $table->getColumn('sales_representative_name')->searchable(
            query: function (Builder $query, string $search): Builder {
                $name = PartnerPool::salesRepresentativeNameQuery();

                return $query->whereRaw('('.$name->toSql().') LIKE ?', [...$name->getBindings(), '%'.$search.'%']);
            },
            isIndividual: true,
        );

        return $table;
    }

    protected function importAction(): Action
    {
        $customer = fn (Get $get): bool => in_array($get('target_type'), ['customer', 'both'], true);
        $accountNeeded = fn (Get $get, PartnerPool $record): bool => $customer($get) && $this->needsPartnerAccount($record);

        return Action::make('importPartner')->label('Átvétel')->icon('heroicon-o-arrow-down-on-square')
            ->visible(fn (PartnerPool $record): bool => Gate::allows('Import:PartnerPool') && $record->partner_active
                && ($record->addrid === null || $record->address_active) && $this->allowedTargets($record) !== [])
            ->modalHeading('ERP-partner átvétele')->modalWidth(Width::FiveExtraLarge)
            ->modalDescription('A kijelölt cím és a partner vehető át. Meglévő adatot és felhasználót nem írunk felül. Vevőnél, ha még nincs felhasználó, az alább javítható e-maillel és névvel aktív partner admin készül aa11 kezdőjelszóval (Create:PartnerUser jog). Meglévő fiók csak külön jóváhagyással csatolható a kijelölt címhez (Update:PartnerUser jog). Beszállítónál ennek a sornak a címkódját és országát használjuk.')
            ->modalSubmitActionLabel('Átvétel jóváhagyása')->modalCancelActionLabel('Mégse')
            ->fillForm(function (PartnerPool $record): array {
                $targets = $this->allowedTargets($record);
                abort_if($targets === [], 403);

                return ['source_batch_id' => $record->batch_id,
                    'erp_code_preview' => $record->erp_partner_code, 'name_preview' => $record->partner_name,
                    'address_preview' => trim(($record->addrid ?? '').' — '.($record->address_name ?? '').' — '.($record->city ?? '').' '.($record->street ?? '')),
                    'address_type_preview' => $record->address_type]
                    + app(PartnerPoolImporter::class)->defaults($record, array_key_exists($record->partner_type, $targets)
                        ? $record->partner_type : array_key_first($targets));
            })
            ->schema([
                Hidden::make('source_batch_id')->required(),
                TextInput::make('erp_code_preview')->label('ERP partnerkód')->disabled()->dehydrated(false),
                TextInput::make('name_preview')->label('Partner neve')->disabled()->dehydrated(false),
                TextInput::make('address_preview')->label('Kiválasztott ERP-cím')->disabled()->dehydrated(false),
                TextInput::make('address_type_preview')->label('ERP címtípus (tájékoztató)')->disabled()->dehydrated(false)
                    ->visible(fn (Get $get): bool => filled($get('address_type_preview'))),
                Select::make('target_type')->label('Átvétel célja')->required()->live()
                    ->options(fn (PartnerPool $record): array => $this->allowedTargets($record)),
                TextInput::make('country')->label('Kétbetűs országkód')->required()->regex('/^[A-Za-z]{2}$/D')
                    ->helperText('Például HU vagy CN. Belső ERP-országazonosító helyett a kétbetűs kódot add meg.'),
                Section::make('Új vevőcím beállításai')->visible($customer)->columns(3)->schema([
                    Textarea::make('suggestion_notice')->label('ERP-javaslatok ellenőrzése')->rows(2)->columnSpanFull()
                        ->disabled()->dehydrated(false)->visible(fn (Get $get): bool => filled($get('suggestion_notice'))),
                    Select::make('price_list_id')->label('Árlista')->options(fn () => PriceList::where('active', true)->orderBy('code')->pluck('code', 'id'))
                        ->searchable()->required($customer),
                    Select::make('currency_id')->label('Pénznem')->options(fn () => Currency::where('active', true)->orderBy('code')->pluck('code', 'id'))
                        ->searchable()->required($customer),
                    Select::make('language_id')->label('Nyelv')->options(fn () => Language::where('active', true)->orderBy('code')->pluck('name', 'id'))
                        ->searchable()->required($customer),
                    Select::make('brand_ids')->label('Engedélyezett márkák')->multiple()->options(fn () => Brand::where('active', true)->orderBy('name')->pluck('name', 'id'))
                        ->searchable()->required($customer),
                    Select::make('order_sheet_type_ids')->label('Engedélyezett rendelőlaptípusok')->multiple()
                        ->options(fn () => OrderSheetType::where('active', true)->orderBy('name')->pluck('name', 'id'))->searchable()->required($customer),
                    Select::make('order_type_ids')->label('Engedélyezett rendeléstípusok')->multiple()
                        ->options(fn () => OrderType::where('active', true)->orderBy('code')->get()->mapWithKeys(fn ($type) => [$type->id => $type->code.' – '.$type->name]))
                        ->searchable()->helperText('Üresen a címhez nem lehet új partneroldali rendelést létrehozni.'),
                    Toggle::make('allow_assortment_ordering')->label('Gyűjtős rendelés engedélyezett')->default(false),
                ]),
                Section::make('Partnerfelhasználó')->visible($customer)->columns(2)
                    ->description('A poolból előre kitöltött adatok itt javíthatók, de a poolt és a meglévő törzsadatokat nem írjuk át. Meglévő saját vagy az adott címhez már csatolt felhasználónál nincs új fiók és nincs jelszócsere.')
                    ->schema([
                        TextInput::make('new_user_email')->label('Új vagy csatolandó felhasználó e-mail címe')->email()->maxLength(255)
                            ->required($accountNeeded)->disabled(fn (Get $get, PartnerPool $record): bool => ! $accountNeeded($get, $record)),
                        TextInput::make('new_user_name')->label('Új felhasználó neve (kapcsolattartó)')->maxLength(255)
                            ->required(fn (Get $get, PartnerPool $record): bool => $accountNeeded($get, $record) && ! $get('attach_existing_user'))
                            ->disabled(fn (Get $get, PartnerPool $record): bool => ! $accountNeeded($get, $record))
                            ->helperText('Csatolásnál a meglévő fiók neve és jelszava megmarad.'),
                        Toggle::make('attach_existing_user')->label('Ha az e-mail címmel már létezik fiók, csatolja a kijelölt címhez')
                            ->default(false)->live()->columnSpanFull()
                            ->visible(fn (): bool => Gate::allows('update', PartnerUser::class))
                            ->disabled(fn (Get $get, PartnerPool $record): bool => ! $accountNeeded($get, $record))
                            ->helperText('Csak az átvett címhez ad hozzáférést. A saját partner, a szerepkör, a név, a jelszó és az aktív állapot változatlan. Nem engedélyezi a partner többi vagy későbbi címét.'),
                    ]),
            ])
            ->action(function (PartnerPool $record, array $data): void {
                abort_unless(static::canAccess(), 403);
                try {
                    $result = app(PartnerPoolImporter::class)->import($record->id, $data['source_batch_id'], $data);
                } catch (ValidationException $exception) {
                    $path = $this->getSchema($this->getMountedActionSchemaName())->getStatePath();
                    throw ValidationException::withMessages(collect($exception->errors())
                        ->mapWithKeys(fn ($messages, $field) => [$path.'.'.$field => $messages])->all());
                }
                Notification::make()->success()->title($result['created'] ? 'Partner átvétele kész' : 'A kiválasztott törzsadatok már léteznek')
                    ->body('Létrehozott rekordok: '.count($result['created']).'. A meglévő adatok változatlanok maradtak.'
                        .($result['partner_user_created'] ? ' Új partnerfelhasználó is létrejött a megadott e-mail címmel.' : '')
                        .($result['partner_user_linked'] ? ' A meglévő fiók hozzáférést kapott kizárólag az átvett címhez; a fiók adatai változatlanok.' : '')
                        .($result['partner_user_linked'] && ! $result['partner_user_active'] ? ' A csatolt fiók továbbra is inaktív.' : ''))->send();
                AdminResourceTable::refreshPreservingState($this);
            });
    }

    protected function allowedTargets(PartnerPool $row): array
    {
        $options = [];
        if ($row->permits('customer') && Gate::allows('create', Partner::class) && Gate::allows('create', PartnerAddress::class)
            && (Gate::allows('create', PartnerUser::class) || Gate::allows('update', PartnerUser::class) || ! $this->needsPartnerAccount($row))) {
            $options['customer'] = 'Vevő';
        }
        if ($row->permits('supplier') && Gate::allows('create', Supplier::class)) {
            $options['supplier'] = 'Beszállító';
        }
        if (count($options) === 2) {
            $options['both'] = 'Vevő és beszállító';
        }

        return $options;
    }

    private function needsPartnerAccount(PartnerPool $row): bool
    {
        $partner = $row->customer;
        if (! $partner) {
            return true;
        }
        if (($partner->users_count ?? $partner->users()->count()) > 0) {
            return false;
        }

        return ! PartnerAddress::where('partner_id', $partner->id)->where('addrid', $row->addrid)->whereHas('additionalUsers')->exists();
    }
}
