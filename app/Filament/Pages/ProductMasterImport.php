<?php

namespace App\Filament\Pages;

use App\Exports\AdminImportTemplate;
use App\Filament\Support\HasImportTemplateDownload;
use App\Models\Brand;
use App\Models\Color;
use App\Models\ColorImage;
use App\Models\ItemMainGroup;
use App\Models\OrderSheetType;
use App\Models\Product;
use App\Models\Season;
use App\Models\Size;
use App\Models\SizeRange;
use App\Models\Sku;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use DateTimeImmutable;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ProductMasterImport extends Page implements Forms\Contracts\HasForms
{
    use Forms\Concerns\InteractsWithForms;
    use HasImportTemplateDownload;
    use HasPageShield;

    private const CLEARABLE_FIELDS = [
        'products' => ['size_range_code', 'catalog_group_name_hu', 'catalog_sort', 'catalog_page',
            'promised_delivery_date', 'material_composition', 'exclusivity'],
        'colors' => ['image_url'],
        'skus' => ['size_code'],
        'assortments' => [],
    ];

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cube';

    protected static string|\UnitEnum|null $navigationGroup = 'Import';

    protected static ?string $navigationLabel = 'Terméktörzs import';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.product-master-import';

    public ?array $data = [];

    public array $sheets = [];

    public array $fatalValidationErrors = [];

    public array $rowValidationErrors = [];

    public array $invalidModelCodes = [];

    public array $validationErrors = [];

    public array $statistics = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Forms\Components\FileUpload::make('file')
                    ->label('Excel fájl')
                    ->storeFiles(false)
                    ->acceptedFileTypes([
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'application/vnd.ms-excel',
                    ])
                    ->required(),
            ])
            ->statePath('data');
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->importTemplateAction(AdminImportTemplate::PRODUCTS),
            Action::make('validate')
                ->label('Validálás')
                ->action('validateImport'),

            Action::make('import')
                ->label('Importálás')
                ->color('success')
                ->requiresConfirmation()
                ->action('import'),
        ];
    }

    public function validateImport(): void
    {
        $this->resetImportState();

        try {
            $spreadsheet = $this->loadSpreadsheetFromUpload();

            if (! $spreadsheet) {
                $this->syncValidationErrors();

                return;
            }

            $this->validateRequiredSheets($spreadsheet);

            if (! count($this->fatalValidationErrors)) {
                $this->validateRequiredColumns(
                    $spreadsheet->getSheetByName('products'),
                    [
                        'model_code',
                        'season_code',
                        'brand_code',
                        'order_sheet_type_code',
                        'item_main_group_code',
                        'size_range_code',
                        'name_hu',
                        'active',
                    ],
                    'products'
                );

                $this->validateRequiredColumns(
                    $spreadsheet->getSheetByName('colors'),
                    [
                        'model_code',
                        'color_code',
                        'name_hu',
                        'sort_order',
                        'image_url',
                        'active',
                    ],
                    'colors'
                );

                $this->validateRequiredColumns(
                    $spreadsheet->getSheetByName('skus'),
                    [
                        'model_code',
                        'color_code',
                        'size_code',
                        'sku_code',
                        'sku_name',
                        'type',
                        'active',
                    ],
                    'skus'
                );

                if ($spreadsheet->getSheetByName('assortments')) {
                    $this->validateRequiredColumns(
                        $spreadsheet->getSheetByName('assortments'),
                        [
                            'model_code',
                            'color_code',
                            'assortment_sku_code',
                            'component_sku_code',
                            'quantity',
                        ],
                        'assortments'
                    );
                }
            }

            if (! count($this->fatalValidationErrors)) {
                $this->loadSheets($spreadsheet);
                $this->validateRows();
            }

            $this->statistics = [
                'Validálás státusz' => count($this->fatalValidationErrors) ? 'Sikertelen' : 'Kész',
                'Fatális hibák' => count($this->fatalValidationErrors),
                'Sorhibák' => count($this->rowValidationErrors),
                'Hibás modellek' => count($this->invalidModelCodes),
                'Product sorok' => count($this->sheets['products'] ?? []),
                'Color sorok' => count($this->sheets['colors'] ?? []),
                'SKU sorok' => count($this->sheets['skus'] ?? []),
                'Assortment sorok' => count($this->sheets['assortments'] ?? []),
            ];
        } catch (\Throwable $e) {
            $this->addFatalError($e->getMessage());

            $this->statistics = [
                'Hiba fájl' => $e->getFile(),
                'Hiba sor' => $e->getLine(),
            ];
        }

        $this->syncValidationErrors();
    }

    public function import(): void
    {
        $this->validateImport();

        if (count($this->fatalValidationErrors)) {
            return;
        }

        $validationStatistics = $this->statistics;
        try {
            DB::transaction(function () {
                $this->importProducts($this->sheets['products'] ?? []);
                $this->importColors($this->sheets['colors'] ?? []);
                $this->importSkus($this->sheets['skus'] ?? []);
                $this->importAssortments($this->sheets['assortments'] ?? []);
            });
        } catch (\Throwable $exception) {
            $reference = (string) Str::uuid();
            Log::error('Terméktörzsimport sikertelen', ['import_reference' => $reference, 'exception' => $exception]);
            $this->statistics = $validationStatistics + ['Import státusz' => 'Sikertelen – a módosítások visszavonva'];
            $this->addFatalError('Az adatmentés megszakadt. Az importálás módosításait visszavontuk. '
                .'A részletes ok a szervernaplóban található. Hibakód: '.$reference);
            $this->syncValidationErrors();

            return;
        }

        $this->statistics['Import státusz'] = 'Sikeres';
    }

    protected function resetImportState(): void
    {
        $this->sheets = [];
        $this->fatalValidationErrors = [];
        $this->rowValidationErrors = [];
        $this->invalidModelCodes = [];
        $this->validationErrors = [];
        $this->statistics = [];
    }

    protected function loadSpreadsheetFromUpload(): ?Spreadsheet
    {
        $file = $this->data['file'] ?? null;

        if (is_array($file)) {
            $file = reset($file);
        }

        if (! $file) {
            $this->addFatalError('Nincs kiválasztott fájl.');

            return null;
        }

        if (! method_exists($file, 'getRealPath')) {
            $this->addFatalError('A feltöltött fájl nem olvasható. Töltsd fel újra az Excel fájlt.');

            return null;
        }

        return IOFactory::load($file->getRealPath());
    }

    protected function validateRequiredSheets(Spreadsheet $spreadsheet): void
    {
        $sheetNames = $spreadsheet->getSheetNames();

        foreach (['products', 'colors', 'skus'] as $sheetName) {
            if (! in_array($sheetName, $sheetNames, true)) {
                $this->addFatalError("Hiányzó munkalap: {$sheetName}");
            }
        }
    }

    protected function validateRequiredColumns(?Worksheet $sheet, array $requiredColumns, string $sheetName): void
    {
        if (! $sheet) {
            $this->addFatalError("Hiányzó vagy nem olvasható munkalap: {$sheetName}");

            return;
        }

        $headerRow = $sheet->rangeToArray(
            'A1:'.$sheet->getHighestColumn().'1',
            null,
            true,
            true,
            true
        );

        $headers = collect($headerRow[1] ?? [])
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->values()
            ->all();

        foreach ($requiredColumns as $column) {
            if (! in_array($column, $headers, true)) {
                $this->addFatalError("{$sheetName}: hiányzó oszlop: {$column}");
            }
        }
    }

    protected function loadSheets(Spreadsheet $spreadsheet): void
    {
        $this->sheets = [
            'products' => $this->sheetToRows($spreadsheet->getSheetByName('products')),
            'colors' => $this->sheetToRows($spreadsheet->getSheetByName('colors')),
            'skus' => $this->sheetToRows($spreadsheet->getSheetByName('skus')),
            'assortments' => $this->sheetToRows($spreadsheet->getSheetByName('assortments')),
        ];
    }

    protected function validateRows(): void
    {
        $seasonCodes = Season::query()->whereNotNull('code')->pluck('code');
        $brandCodes = Brand::query()->whereNotNull('code')->pluck('code');
        $orderSheetTypeCodes = OrderSheetType::query()->whereNotNull('code')->pluck('code');
        $itemMainGroupCodes = ItemMainGroup::query()->whereNotNull('code')->pluck('code');
        $sizeRangeCodes = SizeRange::query()->whereNotNull('code')->pluck('code');
        $sizeCodes = Size::query()->whereNotNull('code')->pluck('code');

        $modelCodes = collect($this->sheets['products'] ?? [])
            ->map(fn ($row) => $this->nullIfEmpty($row['model_code'] ?? null))
            ->filter()
            ->values();

        $colorKeys = collect($this->sheets['colors'] ?? [])
            ->map(function ($row) {
                $modelCode = $this->nullIfEmpty($row['model_code'] ?? null);
                $colorCode = $this->nullIfEmpty($row['color_code'] ?? null);

                return $modelCode && $colorCode ? "{$modelCode}|{$colorCode}" : null;
            })
            ->filter()
            ->values();

        $skuCodes = collect($this->sheets['skus'] ?? [])
            ->map(fn ($row) => $this->nullIfEmpty($row['sku_code'] ?? null))
            ->filter()
            ->values();

        $seenModelCodes = [];
        $existingProducts = Product::with(['season', 'brand', 'orderSheetType', 'itemMainGroup', 'sizeRange'])
            ->whereIn('model_code', $modelCodes)->get()->keyBy('model_code');
        $existingColors = Color::with('product')->whereIn('product_id', $existingProducts->pluck('id'))->get()
            ->keyBy(fn (Color $color) => $color->product->model_code.'|'.$color->code);
        $existingSkus = Sku::with('size')->whereIn('sku_code', $skuCodes)->get()->keyBy('sku_code');

        foreach ($this->sheets['products'] ?? [] as $index => $row) {
            $rowNumber = $row['_source_row_number'] ?? ($index + 2);
            $modelCode = $this->nullIfEmpty($row['model_code'] ?? null);

            if (! $modelCode) {
                $this->addRowError(null, "products {$rowNumber}. sor: hiányzó model_code");

                continue;
            }

            if (isset($seenModelCodes[$modelCode])) {
                $this->addRowError($modelCode, "products {$rowNumber}. sor: duplikált model_code: {$modelCode}");
            }

            $seenModelCodes[$modelCode] = true;

            $row = $this->validationRow($row, $existingProducts->get($modelCode), [
                'name_hu' => 'name_hu', 'season_code' => 'season.code', 'brand_code' => 'brand.code',
                'order_sheet_type_code' => 'orderSheetType.code', 'item_main_group_code' => 'itemMainGroup.code',
                'size_range_code' => 'sizeRange.code', 'catalog_group_name_hu' => 'catalog_group_name_hu',
            ], 'products', $modelCode, $rowNumber);

            foreach (['catalog_group_sort', 'catalog_sort', 'catalog_page'] as $field) {
                $this->validateIntegerValue($modelCode, $row, $field, "products {$rowNumber}. sor",
                    $field === 'catalog_sort' ? 0 : -2147483648, $field === 'catalog_sort' ? 4294967295 : 2147483647);
            }

            if (array_key_exists('visible_to_partners', $row)) {
                try {
                    $this->partnerVisibilityValue($row['visible_to_partners']);
                } catch (InvalidArgumentException) {
                    $this->addRowError($modelCode, "products {$rowNumber}. sor: hibás visible_to_partners (1 = látható, 0 = rejtett)");
                }
            }

            $this->validateRequiredValue($modelCode, $row, 'name_hu', "products {$rowNumber}. sor: hiányzó name_hu");
            $this->validateSharedName($modelCode, $row, 'name', "products {$rowNumber}. sor");
            $this->validateSharedName($modelCode, $row, 'catalog_group_name', "products {$rowNumber}. sor");

            if (array_key_exists('exclusivity', $row) && mb_strlen($this->nullIfEmpty($row['exclusivity']) ?? '') > 100) {
                $this->addRowError($modelCode, "products {$rowNumber}. sor: az exclusivity legfeljebb 100 karakter lehet");
            }

            $this->validateCodeExists($modelCode, $seasonCodes, $row['season_code'] ?? null, "products {$rowNumber}. sor: nem létező season_code");
            $this->validateCodeExists($modelCode, $brandCodes, $row['brand_code'] ?? null, "products {$rowNumber}. sor: nem létező brand_code");
            $this->validateCodeExists($modelCode, $orderSheetTypeCodes, $row['order_sheet_type_code'] ?? null, "products {$rowNumber}. sor: nem létező order_sheet_type_code");
            $this->validateCodeExists($modelCode, $itemMainGroupCodes, $row['item_main_group_code'] ?? null, "products {$rowNumber}. sor: nem létező item_main_group_code");

            $sizeRangeCode = $this->nullIfEmpty($row['size_range_code'] ?? null);

            if ($sizeRangeCode && ! $sizeRangeCodes->contains($sizeRangeCode)) {
                $this->addRowError($modelCode, "products {$rowNumber}. sor: nem létező size_range_code: {$sizeRangeCode}");
            }

            if (array_key_exists('promised_delivery_date', $row)) {
                try {
                    $this->dateValue($row['promised_delivery_date']);
                } catch (InvalidArgumentException) {
                    $this->addRowError(
                        $modelCode,
                        "products {$rowNumber}. sor: hibás promised_delivery_date"
                    );
                }
            }
        }

        foreach ($this->sheets['colors'] ?? [] as $index => $row) {
            $rowNumber = $row['_source_row_number'] ?? ($index + 2);
            $modelCode = $this->nullIfEmpty($row['model_code'] ?? null);
            $colorCode = $this->nullIfEmpty($row['color_code'] ?? null);
            $row = $this->validationRow($row, $existingColors->get($modelCode.'|'.$colorCode),
                ['name_hu' => 'name_hu'], 'colors', $modelCode, $rowNumber);

            if (! $modelCode) {
                $this->addRowError(null, "colors {$rowNumber}. sor: hiányzó model_code");
            } elseif (! $modelCodes->contains($modelCode)) {
                $this->addRowError($modelCode, "colors {$rowNumber}. sor: a model_code nincs a products lapon: {$modelCode}");
            }

            if (! $colorCode) {
                $this->addRowError($modelCode, "colors {$rowNumber}. sor: hiányzó color_code");
            } elseif (strlen($colorCode) > 2) {
                $this->addRowError($modelCode, "colors {$rowNumber}. sor: a color_code maximum 2 karakter lehet: {$colorCode}");
            }

            $this->validateRequiredValue($modelCode, $row, 'name_hu', "colors {$rowNumber}. sor: hiányzó name_hu");
            $this->validateSharedName($modelCode, $row, 'name', "colors {$rowNumber}. sor");
            $this->validateIntegerValue($modelCode, $row, 'sort_order', "colors {$rowNumber}. sor");

            $imageUrl = $this->nullIfEmpty($row['image_url'] ?? null);

            if (
                $imageUrl &&
                ! filter_var($imageUrl, FILTER_VALIDATE_URL) &&
                ! str_starts_with($imageUrl, 'color-images/')
            ) {
                $this->addRowError($modelCode, "colors {$rowNumber}. sor: hibás image_url: {$imageUrl}");
            }
        }

        $seenSkuCodes = [];

        foreach ($this->sheets['skus'] ?? [] as $index => $row) {
            $rowNumber = $row['_source_row_number'] ?? ($index + 2);
            $modelCode = $this->nullIfEmpty($row['model_code'] ?? null);
            $colorCode = $this->nullIfEmpty($row['color_code'] ?? null);
            $skuCode = $this->nullIfEmpty($row['sku_code'] ?? null);
            $row = $this->validationRow($row, $existingSkus->get($skuCode),
                ['sku_name' => 'sku_name', 'size_code' => 'size.code'], 'skus', $modelCode, $rowNumber);
            $sizeCode = $this->nullIfEmpty($row['size_code'] ?? null);

            if (! $modelCode) {
                $this->addRowError(null, "skus {$rowNumber}. sor: hiányzó model_code");
            } elseif (! $modelCodes->contains($modelCode)) {
                $this->addRowError($modelCode, "skus {$rowNumber}. sor: a model_code nincs a products lapon: {$modelCode}");
            }

            if (! $colorCode) {
                $this->addRowError($modelCode, "skus {$rowNumber}. sor: hiányzó color_code");
            } elseif (! $colorKeys->contains("{$modelCode}|{$colorCode}")) {
                $this->addRowError($modelCode, "skus {$rowNumber}. sor: a color_code nincs a colors lapon ehhez a modellhez: {$colorCode}");
            }

            if ($sizeCode && ! $sizeCodes->contains($sizeCode)) {
                $this->addRowError($modelCode, "skus {$rowNumber}. sor: nem létező size_code: {$sizeCode}");
            }

            if (! $skuCode) {
                $this->addRowError($modelCode, "skus {$rowNumber}. sor: hiányzó sku_code");
            } else {
                if (isset($seenSkuCodes[$skuCode])) {
                    $this->addRowError($modelCode, "skus {$rowNumber}. sor: duplikált sku_code az Excelben: {$skuCode}");
                }

                $seenSkuCodes[$skuCode] = true;
            }

            $this->validateRequiredValue($modelCode, $row, 'sku_name', "skus {$rowNumber}. sor: hiányzó sku_name");
        }

        foreach ($this->sheets['assortments'] ?? [] as $index => $row) {
            $rowNumber = $row['_source_row_number'] ?? ($index + 2);
            $modelCode = $this->nullIfEmpty($row['model_code'] ?? null);
            $row = $this->validationRow($row, null, [], 'assortments', $modelCode, $rowNumber);
            $assortmentSkuCode = $this->nullIfEmpty($row['assortment_sku_code'] ?? null);
            $componentSkuCode = $this->nullIfEmpty($row['component_sku_code'] ?? null);
            $quantity = $this->hasImportValue($row['quantity'] ?? null) ? (int) $row['quantity'] :
                $this->existingAssortmentQuantity($row);
            $this->validateIntegerValue($modelCode, $row, 'quantity', "assortments {$rowNumber}. sor", 1);

            if (! $modelCode) {
                $this->addRowError(null, "assortments {$rowNumber}. sor: hiányzó model_code");
            } elseif (! $modelCodes->contains($modelCode)) {
                $this->addRowError($modelCode, "assortments {$rowNumber}. sor: a model_code nincs a products lapon: {$modelCode}");
            }

            if (! $assortmentSkuCode || ! $skuCodes->contains($assortmentSkuCode)) {
                $this->addRowError($modelCode, "assortments {$rowNumber}. sor: nem létező assortment_sku_code az Excel skus lapon: {$assortmentSkuCode}");
            }

            if (! $componentSkuCode || ! $skuCodes->contains($componentSkuCode)) {
                $this->addRowError($modelCode, "assortments {$rowNumber}. sor: nem létező component_sku_code az Excel skus lapon: {$componentSkuCode}");
            }

            if ($quantity <= 0) {
                $this->addRowError($modelCode, "assortments {$rowNumber}. sor: a quantity legyen pozitív egész szám");
            }
        }
    }

    protected function importProducts(array $rows): void
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;

        $seasons = Season::query()->whereNotNull('code')->get()->keyBy('code');
        $brands = Brand::query()->whereNotNull('code')->get()->keyBy('code');
        $types = OrderSheetType::query()->whereNotNull('code')->get()->keyBy('code');
        $groups = ItemMainGroup::query()->whereNotNull('code')->get()->keyBy('code');
        $sizeRanges = SizeRange::query()->whereNotNull('code')->get()->keyBy('code');

        foreach ($rows as $row) {
            $modelCode = $this->nullIfEmpty($row['model_code'] ?? null);

            if (! $modelCode || $this->isInvalidModel($modelCode)) {
                $skipped++;

                continue;
            }

            $product = Product::firstOrNew(['model_code' => $modelCode]);
            $exists = $product->exists;

            $productData = $this->importFieldValues($row, $exists, 'products', [
                'active' => true, 'catalog_group_sort' => 0,
            ], [
                'brand_id' => ['brand_code', fn ($value) => $brands->get($this->nullIfEmpty($value))?->id],
                'order_sheet_type_id' => ['order_sheet_type_code', fn ($value) => $types->get($this->nullIfEmpty($value))?->id],
                'season_id' => ['season_code', fn ($value) => $seasons->get($this->nullIfEmpty($value))?->id],
                'item_main_group_id' => ['item_main_group_code', fn ($value) => $groups->get($this->nullIfEmpty($value))?->id],
                'size_range_id' => ['size_range_code', fn ($value) => $sizeRanges->get($this->nullIfEmpty($value))?->id],
                'name_hu' => ['name_hu', fn ($value) => $this->nullIfEmpty($value)],
                'catalog_group_name_hu' => ['catalog_group_name_hu', fn ($value) => $this->nullIfEmpty($value)],
                'catalog_group_sort' => ['catalog_group_sort', fn ($value) => $this->integerValue($value)],
                'catalog_sort' => ['catalog_sort', fn ($value) => $this->integerValue($value, 0, 4294967295)],
                'catalog_page' => ['catalog_page', fn ($value) => $this->integerValue($value)],
                'active' => ['active', fn ($value) => $this->boolValue($value)],
                'visible_to_partners' => ['visible_to_partners', fn ($value) => $this->partnerVisibilityValue($value)],
                'promised_delivery_date' => ['promised_delivery_date', fn ($value) => $this->dateValue($value)],
                'material_composition' => ['material_composition', fn ($value) => $this->nullIfEmpty($value)],
                'exclusivity' => ['exclusivity', fn ($value) => $this->nullIfEmpty($value)],
            ]);

            $product->forceFill($productData);

            $product->save();

            $exists ? $updated++ : $created++;
        }

        $this->statistics['Termékek létrehozva'] = $created;
        $this->statistics['Termékek frissítve'] = $updated;
        $this->statistics['Termékek kihagyva'] = $skipped;
    }

    protected function importColors(array $rows): void
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;
        $imagesCreated = 0;
        $imagesUpdated = 0;
        $imagesDeleted = 0;

        $products = Product::query()
            ->whereNotNull('model_code')
            ->get()
            ->keyBy('model_code');

        foreach ($rows as $row) {
            $modelCode = $this->nullIfEmpty($row['model_code'] ?? null);
            $colorCode = $this->nullIfEmpty($row['color_code'] ?? null);

            if (! $modelCode || ! $colorCode || $this->isInvalidModel($modelCode)) {
                $skipped++;

                continue;
            }

            $product = $products->get($modelCode);

            if (! $product) {
                $skipped++;

                continue;
            }

            $color = Color::firstOrNew([
                'product_id' => $product->id,
                'code' => $colorCode,
            ]);

            $exists = $color->exists;

            $color->forceFill($this->importFieldValues($row, $exists, 'colors', [
                'name_hu' => $colorCode, 'sort_order' => 0, 'active' => true,
            ], [
                'name_hu' => ['name_hu', fn ($value) => $this->nullIfEmpty($value)],
                'sort_order' => ['sort_order', fn ($value) => $this->integerValue($value)],
                'active' => ['active', fn ($value) => $this->boolValue($value)],
            ]));

            $color->save();

            $exists ? $updated++ : $created++;

            $imageUrl = $this->nullIfEmpty($row['image_url'] ?? null);

            if ($imageUrl === '!!!') {
                $imagesDeleted += ColorImage::where('product_id', $product->id)->where('color_id', $color->id)->delete();

                continue;
            }

            if ($imageUrl) {
                $colorImage = ColorImage::firstOrNew([
                    'product_id' => $product->id,
                    'color_id' => $color->id,
                    'image_url' => $imageUrl,
                ]);

                $imageExists = $colorImage->exists;

                $colorImage->forceFill($this->importFieldValues($row, $imageExists, 'colors', [
                    'sort_order' => 10, 'active' => true,
                ], [
                    'sort_order' => ['sort_order', fn ($value) => $this->integerValue($value)],
                    'active' => ['active', fn ($value) => $this->boolValue($value)],
                ]));

                $colorImage->save();

                $imageExists ? $imagesUpdated++ : $imagesCreated++;
            }
        }

        $this->statistics['Színek létrehozva'] = $created;
        $this->statistics['Színek frissítve'] = $updated;
        $this->statistics['Színek kihagyva'] = $skipped;
        $this->statistics['Színképek létrehozva'] = $imagesCreated;
        $this->statistics['Színképek frissítve'] = $imagesUpdated;
        $this->statistics['Színképhivatkozások törölve'] = $imagesDeleted;
    }

    protected function importSkus(array $rows): void
    {
        $created = 0;
        $updated = 0;
        $skipped = 0;

        $products = Product::query()->whereNotNull('model_code')->get()->keyBy('model_code');
        $sizes = Size::query()->whereNotNull('code')->get()->keyBy('code');

        $colors = Color::query()
            ->with('product')
            ->get()
            ->keyBy(fn (Color $color) => $color->product?->model_code.'|'.$color->code);

        foreach ($rows as $row) {
            $modelCode = $this->nullIfEmpty($row['model_code'] ?? null);
            $colorCode = $this->nullIfEmpty($row['color_code'] ?? null);
            $skuCode = $this->nullIfEmpty($row['sku_code'] ?? null);

            if (! $modelCode || ! $colorCode || ! $skuCode || $this->isInvalidModel($modelCode)) {
                $skipped++;

                continue;
            }

            $product = $products->get($modelCode);
            $color = $colors->get("{$modelCode}|{$colorCode}");

            if (! $product || ! $color) {
                $skipped++;

                continue;
            }

            $sku = Sku::firstOrNew(['sku_code' => $skuCode]);
            $exists = $sku->exists;

            $sku->forceFill([
                'product_id' => $product->id,
                'color_id' => $color->id,
            ] + $this->importFieldValues($row, $exists, 'skus', ['type' => 'normal', 'active' => true], [
                'size_id' => ['size_code', fn ($value) => $sizes->get($this->nullIfEmpty($value))?->id],
                'sku_name' => ['sku_name', fn ($value) => $this->nullIfEmpty($value)],
                'type' => ['type', fn ($value) => $this->nullIfEmpty($value)],
                'active' => ['active', fn ($value) => $this->boolValue($value)],
            ]));

            $sku->save();

            $exists ? $updated++ : $created++;
        }

        $this->statistics['SKU-k létrehozva'] = $created;
        $this->statistics['SKU-k frissítve'] = $updated;
        $this->statistics['SKU-k kihagyva'] = $skipped;
    }

    protected function importAssortments(array $rows): void
    {
        $loaded = 0;
        $skipped = 0;

        $products = Product::query()->whereNotNull('model_code')->get()->keyBy('model_code');

        $colors = Color::query()
            ->with('product')
            ->get()
            ->keyBy(fn (Color $color) => $color->product?->model_code.'|'.$color->code);

        $skus = Sku::query()->whereNotNull('sku_code')->get()->keyBy('sku_code');

        foreach ($rows as $row) {
            $modelCode = $this->nullIfEmpty($row['model_code'] ?? null);
            $colorCode = $this->nullIfEmpty($row['color_code'] ?? null);

            if (! $modelCode || ! $colorCode || $this->isInvalidModel($modelCode)) {
                $skipped++;

                continue;
            }

            $product = $products->get($modelCode);
            $color = $colors->get("{$modelCode}|{$colorCode}");
            $assortmentSku = $skus->get($this->nullIfEmpty($row['assortment_sku_code'] ?? null));
            $componentSku = $skus->get($this->nullIfEmpty($row['component_sku_code'] ?? null));

            if (! $product || ! $color || ! $assortmentSku || ! $componentSku) {
                $skipped++;

                continue;
            }

            if (! $this->hasImportValue($row['quantity'] ?? null)) {
                $skipped++;

                continue;
            }

            $quantity = $this->integerValue($row['quantity'], 1);

            DB::table('item_assortments')->updateOrInsert(
                [
                    'product_id' => $product->id,
                    'color_id' => $color->id,
                    'assortment_sku_id' => $assortmentSku->id,
                    'component_sku_id' => $componentSku->id,
                ],
                [
                    'quantity' => $quantity,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );

            $loaded++;
        }

        $this->statistics['Assortment sorok betöltve'] = $loaded;
        $this->statistics['Assortment sorok kihagyva'] = $skipped;
    }

    protected function sheetToRows(?Worksheet $sheet): array
    {
        if (! $sheet) {
            return [];
        }

        $rows = $sheet->toArray(null, true, true, true);

        if (empty($rows)) {
            return [];
        }

        $headerRow = array_shift($rows);

        $headers = [];

        foreach ($headerRow as $column => $value) {
            $header = trim((string) $value);

            if ($header !== '') {
                $headers[$column] = $header;
            }
        }

        $result = [];

        foreach ($rows as $rowIndex => $row) {
            $item = [];

            foreach ($headers as $column => $header) {
                $item[$header] = $row[$column] ?? null;
                if (in_array($header, ['visible_to_partners', 'active'], true)) {
                    // Preserve native Excel FALSE/0 rather than treating formatted false as a blank cell.
                    $item[$header] = $sheet->getCell($column.($rowIndex + 2))->getCalculatedValue();
                }
                if (in_array($header, ['promised_delivery_date', 'catalog_group_sort', 'catalog_sort', 'catalog_page', 'sort_order', 'quantity'], true)) {
                    // Keep date serials and integer cells independent of locale/display formatting.
                    // Other columns retain their formatting (for example zero-padded codes).
                    $rawValue = $sheet->getCell($column.($rowIndex + 2))->getCalculatedValue();
                    if (is_numeric($rawValue)) {
                        $item[$header] = $rawValue;
                    }
                }
            }

            $hasValue = collect($item)
                ->filter(fn ($value) => trim((string) $value) !== '')
                ->isNotEmpty();

            if ($hasValue) {
                $item['_source_row_number'] = $rowIndex + 2;
                $result[] = $item;
            }
        }

        return $result;
    }

    private function hasImportValue(mixed $value): bool
    {
        return $value !== null && (! is_string($value) || trim($value) !== '');
    }

    private function isClearMarker(mixed $value): bool
    {
        return is_string($value) && trim($value) === '!!!';
    }

    /** Validate the resulting values without copying stored data into the import payload. */
    private function validationRow(array $row, ?Model $existing, array $fields,
        string $sheet, ?string $modelCode, int $rowNumber): array
    {
        foreach ($row as $column => $value) {
            if ($this->isClearMarker($value)) {
                if (! in_array($column, self::CLEARABLE_FIELDS[$sheet], true)) {
                    $hint = 'Ez az azonosító vagy kötelező mező nem törölhető. A 0 értéket külön kell megadni.';
                    $this->addRowError($modelCode, "{$sheet} {$rowNumber}. sor: a {$column} mezőben a !!! nem használható. {$hint}");
                }
                $row[$column] = null;
            } elseif (! $this->hasImportValue($value) && $existing && isset($fields[$column])) {
                $row[$column] = data_get($existing, $fields[$column]);
            }
        }

        foreach ($fields as $column => $attribute) {
            if (! array_key_exists($column, $row) && $existing) {
                $row[$column] = data_get($existing, $attribute);
            }
        }

        return $row;
    }

    /** Only explicit cells become updates; a blank is never an implicit reset. */
    private function importFieldValues(array $row, bool $exists, string $sheet, array $defaults, array $fields): array
    {
        $data = $exists ? [] : $defaults;
        foreach ($fields as $attribute => [$column, $convert]) {
            $value = $row[$column] ?? null;
            if ($this->isClearMarker($value)) {
                if (! in_array($column, self::CLEARABLE_FIELDS[$sheet], true)) {
                    throw new InvalidArgumentException("A {$column} mező nem törölhető.");
                }
                $data[$attribute] = null;
            } elseif ($this->hasImportValue($value)) {
                $data[$attribute] = $convert($value);
            }
        }

        return $data;
    }

    private function existingAssortmentQuantity(array $row): ?int
    {
        return DB::table('item_assortments as components')
            ->join('products', 'products.id', '=', 'components.product_id')
            ->join('colors', 'colors.id', '=', 'components.color_id')
            ->join('skus as packs', 'packs.id', '=', 'components.assortment_sku_id')
            ->join('skus as items', 'items.id', '=', 'components.component_sku_id')
            ->where('products.model_code', $row['model_code'] ?? '')
            ->where('colors.code', $row['color_code'] ?? '')
            ->where('packs.sku_code', $row['assortment_sku_code'] ?? '')
            ->where('items.sku_code', $row['component_sku_code'] ?? '')
            ->value('components.quantity');
    }

    private function integerValue(mixed $value, int $min = -2147483648, int $max = 2147483647): ?int
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        if (! is_scalar($value) || is_bool($value) || ! preg_match('/^[+-]?\d+$/D', trim((string) $value))
            || (float) $value < $min || (float) $value > $max) {
            throw new InvalidArgumentException("Egész szám szükséges ({$min} és {$max} között).");
        }

        return (int) $value;
    }

    private function validateIntegerValue(?string $modelCode, array $row, string $field, string $context,
        int $min = -2147483648, int $max = 2147483647): void
    {
        try {
            $this->integerValue($row[$field] ?? null, $min, $max);
        } catch (InvalidArgumentException $exception) {
            $value = mb_substr(is_scalar($row[$field]) ? (string) $row[$field] : '[nem szám]', 0, 100);
            $this->addRowError($modelCode, "{$context} (modell: {$modelCode}): hibás {$field}: „{$value}”. ".$exception->getMessage());
        }
    }

    protected function validateRequiredValue(?string $modelCode, array $row, string $column, string $message): void
    {
        if (! $this->nullIfEmpty($row[$column] ?? null)) {
            $this->addRowError($modelCode, $message);
        }
    }

    private function validateSharedName(?string $modelCode, array $row, string $field, string $context): void
    {
        $legacyValue = $this->nullIfEmpty($row[$field.'_en'] ?? null);
        if ($legacyValue !== null && $legacyValue !== $this->nullIfEmpty($row[$field.'_hu'] ?? null)) {
            $this->addRowError($modelCode, "{$context}: a {$field}_en eltér a közös {$field}_hu értékétől. Egységesítsd a nevet, vagy hagyd üresen a régi angol oszlopot.");
        }
    }

    protected function validateCodeExists(?string $modelCode, $validCodes, mixed $value, string $message): void
    {
        $code = $this->nullIfEmpty($value);

        if (! $code) {
            $this->addRowError($modelCode, "{$message}: hiányzó érték");

            return;
        }

        if (! $validCodes->contains($code)) {
            $this->addRowError($modelCode, "{$message}: {$code}");
        }
    }

    protected function addFatalError(string $message): void
    {
        $this->fatalValidationErrors[] = $message;
    }

    protected function addRowError(?string $modelCode, string $message): void
    {
        $this->rowValidationErrors[] = $message;

        $modelCode = $this->nullIfEmpty($modelCode);

        if ($modelCode) {
            $this->invalidModelCodes[$modelCode] = true;
        }
    }

    protected function syncValidationErrors(): void
    {
        $this->validationErrors = array_merge(
            $this->fatalValidationErrors,
            $this->rowValidationErrors
        );
    }

    protected function isInvalidModel(?string $modelCode): bool
    {
        $modelCode = $this->nullIfEmpty($modelCode);

        return $modelCode && isset($this->invalidModelCodes[$modelCode]);
    }

    protected function boolValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        $value = strtolower(trim((string) $value));

        return in_array($value, ['1', 'true', 'yes', 'igen', 'y'], true);
    }

    protected function partnerVisibilityValue(mixed $value): ?bool
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return null;
        }
        if (is_bool($value)) {
            return $value;
        }
        $value = mb_strtolower(trim((string) $value));

        return match ($value) {
            '1', 'true', 'yes', 'igen', 'y' => true,
            '0', 'false', 'no', 'nem', 'n' => false,
            default => throw new InvalidArgumentException('Hibás partneroldali láthatóság.'),
        };
    }

    protected function dateValue(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $value = $this->nullIfEmpty($value);

        if ($value === null) {
            return null;
        }

        if (is_numeric($value)) {
            try {
                return ExcelDate::excelToDateTimeObject((float) $value)
                    ->format('Y-m-d');
            } catch (\Throwable) {
                throw new InvalidArgumentException('Érvénytelen Excel-dátum.');
            }
        }

        foreach ([
            '!Y-m-d',
            '!Y.m.d',
            '!Y.m.d.',
            '!Y. m. d',
            '!Y. m. d.',
            '!d.m.Y',
            '!d.m.Y.',
            '!d/m/Y',
        ] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value);
            $errors = DateTimeImmutable::getLastErrors();

            if (
                $date !== false
                && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
            ) {
                return $date->format('Y-m-d');
            }
        }

        throw new InvalidArgumentException('Érvénytelen dátum.');
    }

    protected function nullIfEmpty(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
