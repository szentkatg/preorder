<?php

namespace Tests\Feature\Admin;

use App\Exports\AdminImportTemplate;
use App\Filament\Pages\ProductMasterImport;
use App\Models\Color;
use App\Models\ColorImage;
use App\Models\Product;
use App\Models\Size;
use App\Models\SizeRange;
use App\Models\Sku;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProductMasterImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_rows_are_identified_by_headers_regardless_of_column_order(): void
    {
        $sheet = (new Spreadsheet)->getActiveSheet();
        $sheet->fromArray([
            ['name_hu', 'promised_delivery_date', 'model_code'],
            ['Teszt termék', '2027-01-15', 'TEST001'],
        ]);

        $rows = $this->importPage()->rowsFromSheet($sheet);

        $this->assertSame('TEST001', $rows[0]['model_code']);
        $this->assertSame('Teszt termék', $rows[0]['name_hu']);
        $this->assertSame('2027-01-15', $rows[0]['promised_delivery_date']);
    }

    public function test_product_import_saves_and_validates_promised_delivery_date(): void
    {
        $this->createProductReferences();

        $row = [
            'active' => 1,
            'name_hu' => 'Teszt termék',
            'item_main_group_code' => 'TST',
            'order_sheet_type_code' => 'STD',
            'brand_code' => 'BR',
            'season_code' => 'S01',
            'model_code' => 'TEST001',
            'size_range_code' => null,
            'promised_delivery_date' => '2027. 01. 15.',
            'material_composition' => '100% pamut',
        ];

        $page = $this->importPage();

        $this->assertSame([], $page->validateProductRows([$row]));

        $page->importProductRows([$row]);

        $product = Product::query()->where('model_code', 'TEST001')->firstOrFail();

        $this->assertSame('2027-01-15', $product->promised_delivery_date);
        $this->assertSame('100% pamut', $product->material_composition);

        $rowWithoutDate = $row;
        unset($rowWithoutDate['promised_delivery_date']);
        unset($rowWithoutDate['material_composition']);
        $rowWithoutDate['name_hu'] = 'Frissített teszt termék';

        $page->importProductRows([$rowWithoutDate]);

        $this->assertSame(
            '2027-01-15',
            $product->refresh()->promised_delivery_date,
        );
        $this->assertSame('100% pamut', $product->material_composition);

        $invalidRow = $row;
        $invalidRow['promised_delivery_date'] = '2027-02-31';

        $this->assertNotEmpty($this->importPage()->validateProductRows([$invalidRow]));
    }

    #[DataProvider('deliveryDateFormats')]
    public function test_hyphenated_and_dotted_dates_are_accepted_from_spreadsheet_rows_and_saved_identically(string $input): void
    {
        $this->createProductReferences();
        $sheet = (new Spreadsheet)->getActiveSheet();
        $sheet->fromArray([
            ['model_code', 'name_hu', 'season_code', 'brand_code', 'order_sheet_type_code', 'item_main_group_code', 'promised_delivery_date'],
            ['DATE-TEST', 'Dátum teszt', 'S01', 'BR', 'STD', 'TST', $input],
        ]);
        $page = $this->importPage();
        $rows = $page->rowsFromSheet($sheet);
        $this->assertSame([], $page->validateProductRows($rows));
        $page->importProductRows($rows);
        $this->assertSame('2026-09-30', Product::where('model_code', 'DATE-TEST')->firstOrFail()->promised_delivery_date);

        $rows[0]['promised_delivery_date'] = '2026.09.31';
        $this->assertNotEmpty($page->validateProductRows($rows));
        $this->assertSame('2026-09-30', Product::where('model_code', 'DATE-TEST')->firstOrFail()->promised_delivery_date);
    }

    public static function deliveryDateFormats(): array
    {
        return [
            'hyphenated' => ['2026-09-30'],
            'dotted' => ['2026.09.30'],
        ];
    }

    #[DataProvider('excelDeliveryDateFormats')]
    public function test_real_excel_dates_ignore_display_format_during_validation_and_import(string $format, mixed $value): void
    {
        $this->createProductReferences();
        $sheet = (new Spreadsheet)->getActiveSheet();
        $sheet->fromArray([
            ['model_code', 'name_hu', 'season_code', 'brand_code', 'order_sheet_type_code', 'item_main_group_code', 'promised_delivery_date'],
            ['EXCEL-DATE', 'Excel dátum teszt', 'S01', 'BR', 'STD', 'TST', $value],
        ]);
        $sheet->getStyle('G2')->getNumberFormat()->setFormatCode($format);
        if (is_string($value) && str_starts_with($value, '=')) {
            // A previous export's global value binder may intentionally escape formulas.
            $sheet->setCellValueExplicit('G2', $value, DataType::TYPE_FORMULA);
        }
        $page = $this->importPage();
        $rows = $page->rowsFromSheet($sheet);
        $this->assertEquals(46295, $rows[0]['promised_delivery_date']);
        $this->assertSame([], $page->validateProductRows($rows));
        $page->importProductRows($rows);
        $this->assertSame('2026-09-30', Product::where('model_code', 'EXCEL-DATE')->firstOrFail()->promised_delivery_date);
    }

    public static function excelDeliveryDateFormats(): array
    {
        return [
            'US display used in the W26 workbook' => ['m/d/yyyy', 46295],
            'Hungarian dotted display' => ['yyyy.mm.dd', 46295],
            'ISO display' => ['yyyy-mm-dd', 46295],
            'date and time display' => ['m/d/yyyy h:mm AM/PM', 46295],
            'date formula' => ['m/d/yyyy', '=DATE(2026,9,30)'],
        ];
    }

    public function test_date_cell_coordinates_survive_blank_rows_and_other_columns_keep_zero_padding(): void
    {
        $sheet = (new Spreadsheet)->getActiveSheet();
        $sheet->fromArray([
            ['model_code', 'promised_delivery_date'],
            [1, 46295],
            [null, null],
            [2, 46280],
        ]);
        $sheet->getStyle('A2:A4')->getNumberFormat()->setFormatCode('00000');
        $sheet->getStyle('B2:B4')->getNumberFormat()->setFormatCode('m/d/yyyy');
        $rows = $this->importPage()->rowsFromSheet($sheet);
        $this->assertCount(2, $rows);
        $this->assertSame('00001', $rows[0]['model_code']);
        $this->assertSame('00002', $rows[1]['model_code']);
        $this->assertEquals(46295, $rows[0]['promised_delivery_date']);
        $this->assertEquals(46280, $rows[1]['promised_delivery_date']);
    }

    private function importPage(): ProductMasterImport
    {
        return new class extends ProductMasterImport
        {
            public function rowsFromSheet(Worksheet $sheet): array
            {
                return $this->sheetToRows($sheet);
            }

            public function validateProductRows(array $rows, array $colors = [], array $skus = [], array $assortments = []): array
            {
                $this->resetImportState();
                $this->sheets = [
                    'products' => $rows,
                    'colors' => $colors,
                    'skus' => $skus,
                    'assortments' => $assortments,
                ];
                $this->validateRows();

                return $this->rowValidationErrors;
            }

            public function importProductRows(array $rows): void
            {
                $this->importProducts($rows);
            }

            public function importColorRows(array $rows): void
            {
                $this->importColors($rows);
            }

            public function importSkuRows(array $rows): void
            {
                $this->importSkus($rows);
            }

            public function importAssortmentRows(array $rows): void
            {
                $this->importAssortments($rows);
            }
        };
    }

    #[DataProvider('invalidIntegerFields')]
    public function test_invalid_integer_fields_report_model_and_field_before_any_model_update(string $field, mixed $value): void
    {
        $this->createProductReferences();
        $row = ['model_code' => 'TEST001', 'season_code' => 'S01', 'brand_code' => 'BR', 'order_sheet_type_code' => 'STD',
            'item_main_group_code' => 'TST', 'name_hu' => 'Eredeti termék', 'catalog_page' => 12, 'active' => 1];
        $page = $this->importPage();
        $page->importProductRows([$row]);
        $bad = array_replace($row, [$field => $value, 'name_hu' => 'Nem menthető']);
        $errors = $page->validateProductRows([$bad]);
        $message = implode(' ', $errors);
        $this->assertStringContainsString('products 2. sor', $message);
        $this->assertStringContainsString('TEST001', $message);
        $this->assertStringContainsString($field, $message);
        $page->importProductRows([$bad]);
        $product = Product::where('model_code', 'TEST001')->sole();
        $this->assertSame('Eredeti termék', $product->name_hu);
        $this->assertEquals(12, $product->catalog_page);
    }

    public static function invalidIntegerFields(): array
    {
        return [
            'reported import error' => ['catalog_page', 'NOFRI'],
            'fractional page' => ['catalog_page', 12.5],
            'page overflow' => ['catalog_page', '2147483648'],
            'page underflow' => ['catalog_page', '-2147483649'],
            'not a scalar' => ['catalog_page', ['12']],
            'page boolean' => ['catalog_page', true],
            'fractional group sort' => ['catalog_group_sort', '2.5'],
            'text group sort' => ['catalog_group_sort', 'FIRST'],
            'negative unsigned sort' => ['catalog_sort', -1],
            'sort overflow' => ['catalog_sort', '4294967296'],
            'text sort' => ['catalog_sort', 'LAST'],
        ];
    }

    public function test_integer_validation_accepts_blanks_whole_numbers_and_database_bounds(): void
    {
        $this->createProductReferences();
        $page = $this->importPage();
        $base = ['model_code' => 'TEST001', 'season_code' => 'S01', 'brand_code' => 'BR', 'order_sheet_type_code' => 'STD',
            'item_main_group_code' => 'TST', 'name_hu' => 'Termék', 'active' => 1];
        foreach ([['catalog_page' => null, 'catalog_sort' => '', 'catalog_group_sort' => ' '],
            ['catalog_page' => 12.0, 'catalog_sort' => ' 0010 ', 'catalog_group_sort' => 0],
            ['catalog_page' => '2147483647', 'catalog_sort' => '4294967295', 'catalog_group_sort' => '-2147483648']] as $fields) {
            $row = $base + $fields;
            $this->assertSame([], $page->validateProductRows([$row]));
            $page->importProductRows([$row]);
        }
        $product = Product::where('model_code', 'TEST001')->sole();
        $this->assertEquals(2147483647, $product->catalog_page);
        $this->assertEquals(4294967295, $product->catalog_sort);
    }

    public function test_formatted_excel_numbers_are_read_as_numbers_and_error_keeps_physical_row_after_blanks(): void
    {
        $this->createProductReferences();
        $sheet = (new Spreadsheet)->getActiveSheet();
        $sheet->fromArray([['model_code', 'catalog_page'], [null, null], ['TEST001', 12], ['TEST002', 'NOFRI']]);
        $sheet->getStyle('B3')->getNumberFormat()->setFormatCode('#,##0.00');
        $page = $this->importPage();
        $rows = $page->rowsFromSheet($sheet);
        $this->assertEquals(12, $rows[0]['catalog_page']);
        $this->assertSame(3, $rows[0]['_source_row_number']);
        $base = ['season_code' => 'S01', 'brand_code' => 'BR', 'order_sheet_type_code' => 'STD',
            'item_main_group_code' => 'TST', 'name_hu' => 'Termék', 'active' => 1];
        $rows = array_map(fn ($row) => $row + $base, $rows);
        $errors = $page->validateProductRows($rows);
        $this->assertStringContainsString('products 4. sor (modell: TEST002): hibás catalog_page', implode(' ', $errors));
        $page->importProductRows($rows);
        $this->assertDatabaseHas('products', ['model_code' => 'TEST001', 'catalog_page' => 12]);
        $this->assertDatabaseMissing('products', ['model_code' => 'TEST002']);
    }

    public function test_failed_import_rolls_back_earlier_writes_and_returns_a_safe_error_instead_of_a_failed_page(): void
    {
        $this->createProductReferences();
        Log::spy();
        $page = new class extends ProductMasterImport
        {
            public function validateImport(): void
            {
                $this->resetImportState();
                $this->statistics = ['Validálás státusz' => 'Kész'];
                $this->sheets = ['products' => [['model_code' => 'ROLLBACK', 'season_code' => 'S01', 'brand_code' => 'BR',
                    'order_sheet_type_code' => 'STD', 'item_main_group_code' => 'TST', 'name_hu' => 'Visszavonandó']]];
            }

            protected function importColors(array $rows): void
            {
                throw new \RuntimeException('private SQL diagnostic with sensitive internal details');
            }
        };
        $page->import();
        $this->assertDatabaseMissing('products', ['model_code' => 'ROLLBACK']);
        $this->assertStringStartsWith('Sikertelen', $page->statistics['Import státusz']);
        $this->assertArrayNotHasKey('Termékek létrehozva', $page->statistics);
        $this->assertStringContainsString('Hibakód:', implode(' ', $page->fatalValidationErrors));
        $this->assertStringNotContainsString('private SQL', implode(' ', $page->validationErrors));
        $this->assertSame($page->fatalValidationErrors, $page->validationErrors);
        Log::shouldHaveReceived('error')->once()->withArgs(fn ($message, $context) => $message === 'Terméktörzsimport sikertelen'
            && isset($context['import_reference'], $context['exception']));
    }

    public function test_invalid_color_sort_and_fractional_assortment_quantity_reject_their_entire_model(): void
    {
        $this->createProductReferences();
        $product = ['model_code' => 'TEST001', 'season_code' => 'S01', 'brand_code' => 'BR', 'order_sheet_type_code' => 'STD',
            'item_main_group_code' => 'TST', 'name_hu' => 'Termék'];
        $color = ['model_code' => 'TEST001', 'color_code' => 'BK', 'name_hu' => 'BLACK', 'sort_order' => 'FIRST'];
        $page = $this->importPage();
        $errors = $page->validateProductRows([$product], [$color]);
        $this->assertStringContainsString('colors 2. sor (modell: TEST001): hibás sort_order', implode(' ', $errors));
        $page->importProductRows([$product]);
        $page->importColorRows([$color]);
        $this->assertDatabaseMissing('products', ['model_code' => 'TEST001']);
        $color['sort_order'] = 1;
        $skus = array_map(fn ($code) => ['model_code' => 'TEST001', 'color_code' => 'BK', 'sku_code' => $code, 'sku_name' => $code], ['PACK', 'EACH']);
        $errors = $page->validateProductRows([$product], [$color], $skus, [['model_code' => 'TEST001',
            'assortment_sku_code' => 'PACK', 'component_sku_code' => 'EACH', 'quantity' => 2.5]]);
        $this->assertStringContainsString('assortments 2. sor (modell: TEST001): hibás quantity', implode(' ', $errors));
        $page->importProductRows([$product]);
        $this->assertDatabaseMissing('products', ['model_code' => 'TEST001']);
    }

    #[DataProvider('legacyNames')]
    public function test_optional_legacy_columns_are_compatible_but_conflicts_skip_the_entire_model(?string $legacyName, ?string $legacyGroup, ?string $legacyColor, bool $valid): void
    {
        $this->createProductReferences();
        $products = [['model_code' => 'TEST001', 'season_code' => 'S01', 'brand_code' => 'BR',
            'order_sheet_type_code' => 'STD', 'item_main_group_code' => 'TST', 'name_hu' => 'EMIRO',
            'name_en' => $legacyName, 'catalog_group_name_hu' => 'SIDE BAGS', 'catalog_group_name_en' => $legacyGroup]];
        $colors = [['model_code' => 'TEST001', 'color_code' => '01', 'name_hu' => 'BLACK', 'name_en' => $legacyColor]];
        $page = $this->importPage();
        $errors = $page->validateProductRows($products, $colors);
        $this->assertSame($valid, $errors === []);
        if (! $valid) {
            $this->assertStringContainsString('eltér a közös', implode(' ', $errors));
            $this->assertArrayHasKey('TEST001', $page->invalidModelCodes);
        }
        $page->importProductRows($products);
        $page->importColorRows($colors);
        $this->assertSame($valid ? 1 : 0, Product::count());
        $this->assertSame($valid ? 1 : 0, Color::count());
        if ($valid) {
            $this->assertSame('EMIRO', Product::first()->name_hu);
            $this->assertSame('SIDE BAGS', Product::first()->catalog_group_name_hu);
            $this->assertSame('BLACK', Color::first()->name_hu);
        }
    }

    public static function legacyNames(): array
    {
        return [
            'empty columns' => [null, '', null, true],
            'identical legacy columns' => ['EMIRO', 'SIDE BAGS', 'BLACK', true],
            'surrounding import whitespace' => [' EMIRO ', 'SIDE BAGS', ' BLACK ', true],
            'conflicting model name' => ['OTHER', 'SIDE BAGS', 'BLACK', false],
            'conflicting catalog group' => ['EMIRO', 'SHOULDER BAGS', 'BLACK', false],
            'conflicting color' => ['EMIRO', 'SIDE BAGS', 'WHITE', false],
        ];
    }

    public function test_product_visibility_import_preserves_existing_values_and_defaults_new_products_to_hidden(): void
    {
        $this->createProductReferences();
        $row = ['model_code' => 'TEST001', 'season_code' => 'S01', 'brand_code' => 'BR', 'order_sheet_type_code' => 'STD',
            'item_main_group_code' => 'TST', 'name_hu' => 'Model', 'active' => 1];
        $page = $this->importPage();
        $page->importProductRows([$row]);
        $product = Product::where('model_code', 'TEST001')->firstOrFail();
        $this->assertFalse($product->visible_to_partners);
        $this->assertTrue((bool) $product->active);
        foreach ([1, 0, 'igen', 'nem', true, false] as $value) {
            $data = $row + ['visible_to_partners' => $value];
            $this->assertSame([], $page->validateProductRows([$data]));
            $page->importProductRows([$data]);
            $this->assertSame(in_array($value, [1, 'igen', true], true), $product->fresh()->visible_to_partners);
        }
        $product->update(['visible_to_partners' => true]);
        foreach ([$row, $row + ['visible_to_partners' => ''], $row + ['visible_to_partners' => null]] as $data) {
            $page->importProductRows([$data]);
            $this->assertTrue($product->fresh()->visible_to_partners);
        }
        $invalid = $row + ['visible_to_partners' => 'maybe'];
        $errors = $page->validateProductRows([$invalid]);
        $this->assertStringContainsString('visible_to_partners', implode(' ', $errors));
        $page->importProductRows([$invalid]);
        $this->assertTrue($product->fresh()->visible_to_partners);
    }

    public function test_visibility_boolean_excel_cells_and_reordered_headers_are_preserved(): void
    {
        $sheet = (new Spreadsheet)->getActiveSheet();
        $sheet->fromArray([['visible_to_partners', 'model_code'], [true, 'SHOW'], [false, 'HIDE'], [0, 'ZERO'], [null, 'KEEP']], null, 'A1', true);
        $rows = $this->importPage()->rowsFromSheet($sheet);
        $this->assertTrue($rows[0]['visible_to_partners']);
        $this->assertFalse($rows[1]['visible_to_partners']);
        $this->assertSame(0, $rows[2]['visible_to_partners']);
        $this->assertNull($rows[3]['visible_to_partners']);
    }

    public function test_exclusivity_import_is_optional_supports_a_hundred_unicode_characters_and_can_be_cleared(): void
    {
        $this->createProductReferences();
        $row = ['model_code' => 'TEST001', 'season_code' => 'S01', 'brand_code' => 'BR', 'order_sheet_type_code' => 'STD',
            'item_main_group_code' => 'TST', 'name_hu' => 'Model', 'active' => 1];
        $value = str_repeat('Ő', 100);
        $page = $this->importPage();
        $this->assertSame([], $page->validateProductRows([$row + ['exclusivity' => $value]]));
        $page->importProductRows([$row + ['exclusivity' => $value]]);
        $product = Product::where('model_code', 'TEST001')->firstOrFail();
        $this->assertSame($value, $product->exclusivity);
        $page->importProductRows([$row]);
        $this->assertSame($value, $product->fresh()->exclusivity);
        $page->importProductRows([$row + ['exclusivity' => '']]);
        $this->assertSame($value, $product->fresh()->exclusivity);
        $page->importProductRows([$row + ['exclusivity' => '!!!']]);
        $this->assertNull($product->fresh()->exclusivity);
        $sheet = (new Spreadsheet)->getActiveSheet();
        $sheet->fromArray([['exclusivity', 'model_code'], ['Partner neve', 'TEST001']]);
        $this->assertSame('Partner neve', $page->rowsFromSheet($sheet)[0]['exclusivity']);
    }

    public function test_overlength_exclusivity_is_a_model_validation_error_and_does_not_overwrite_existing_data(): void
    {
        $this->createProductReferences();
        $row = ['model_code' => 'TEST001', 'season_code' => 'S01', 'brand_code' => 'BR', 'order_sheet_type_code' => 'STD',
            'item_main_group_code' => 'TST', 'name_hu' => 'Model', 'active' => 1, 'exclusivity' => 'Eredeti jelölés'];
        $page = $this->importPage();
        $page->importProductRows([$row]);
        $invalid = array_replace($row, ['exclusivity' => str_repeat('Á', 101), 'name_hu' => 'Must not change']);
        $errors = $page->validateProductRows([$invalid]);
        $this->assertStringContainsString('exclusivity legfeljebb 100 karakter', implode(' ', $errors));
        $page->importProductRows([$invalid]);
        $product = Product::where('model_code', 'TEST001')->firstOrFail();
        $this->assertSame('Eredeti jelölés', $product->exclusivity);
        $this->assertSame('Model', $product->name_hu);
    }

    #[DataProvider('blankCells')]
    public function test_blank_cells_preserve_product_color_sku_and_image_data(mixed $blank): void
    {
        [$page, $product, $color, $sku] = $this->patchFixture();
        $image = ColorImage::create(['product_id' => $product->id, 'color_id' => $color->id,
            'image_url' => 'color-images/keep.jpg', 'sort_order' => 7, 'active' => false]);
        $productBefore = $product->fresh()->getAttributes();
        $colorBefore = $color->fresh()->getAttributes();
        $skuBefore = $sku->fresh()->getAttributes();
        $products = [array_fill_keys(['name_hu', 'season_code', 'brand_code', 'order_sheet_type_code',
            'item_main_group_code', 'size_range_code', 'catalog_group_name_hu', 'catalog_group_sort',
            'catalog_sort', 'catalog_page', 'material_composition', 'exclusivity', 'promised_delivery_date',
            'active', 'visible_to_partners'], $blank) + ['model_code' => 'PATCH']];
        $colors = [['model_code' => 'PATCH', 'color_code' => '01'] +
            array_fill_keys(['name_hu', 'sort_order', 'active', 'image_url'], $blank)];
        $skus = [['model_code' => 'PATCH', 'color_code' => '01', 'sku_code' => 'PATCH-S'] +
            array_fill_keys(['sku_name', 'size_code', 'type', 'active'], $blank)];
        $this->assertSame([], $page->validateProductRows($products, $colors, $skus));
        $page->importProductRows($products);
        $page->importColorRows($colors);
        $page->importSkuRows($skus);
        foreach ([[$productBefore, $product->fresh()], [$colorBefore, $color->fresh()], [$skuBefore, $sku->fresh()]] as [$before, $record]) {
            unset($before['updated_at']);
            $after = $record->getAttributes();
            unset($after['updated_at']);
            $this->assertSame($before, $after);
        }
        // Even when the URL is provided, empty image attributes are not reset.
        $colors[0]['image_url'] = $image->image_url;
        $page->importColorRows($colors);
        $this->assertEquals(7, $image->fresh()->sort_order);
        $this->assertFalse((bool) $image->fresh()->active);
    }

    public static function blankCells(): array
    {
        return ['null' => [null], 'empty string' => [''], 'whitespace' => ['  ']];
    }

    public function test_missing_optional_columns_do_not_reset_catalog_data(): void
    {
        [$page, $product, $color, $sku] = $this->patchFixture();
        $this->assertSame([], $page->validateProductRows([['model_code' => 'PATCH']]));
        $page->importProductRows([['model_code' => 'PATCH']]);
        $this->assertEquals(12, $product->fresh()->catalog_page);
        $this->assertEquals(40, $product->fresh()->catalog_sort);
        $this->assertEquals(30, $product->fresh()->catalog_group_sort);
        $this->assertSame('CATALOG', $product->fresh()->catalog_group_name_hu);
    }

    public function test_marker_clears_only_nullable_fields_and_explicit_zero_values_are_written(): void
    {
        [$page, $product, $color, $sku] = $this->patchFixture();
        $products = [['model_code' => 'PATCH', 'size_range_code' => ' !!! ', 'catalog_group_name_hu' => '!!!',
            'catalog_sort' => '!!!', 'catalog_page' => '!!!', 'promised_delivery_date' => '!!!',
            'material_composition' => '!!!', 'exclusivity' => '!!!', 'catalog_group_sort' => 0,
            'active' => 0, 'visible_to_partners' => false]];
        $colors = [['model_code' => 'PATCH', 'color_code' => '01', 'sort_order' => 0, 'active' => false]];
        $skus = [['model_code' => 'PATCH', 'color_code' => '01', 'sku_code' => 'PATCH-S', 'size_code' => '!!!', 'active' => 0]];
        $this->assertSame([], $page->validateProductRows($products, $colors, $skus));
        $page->importProductRows($products);
        $page->importColorRows($colors);
        $page->importSkuRows($skus);
        foreach (['size_range_id', 'catalog_group_name_hu', 'catalog_sort', 'catalog_page',
            'promised_delivery_date', 'material_composition', 'exclusivity'] as $field) {
            $this->assertNull($product->fresh()->getAttribute($field), $field);
        }
        $this->assertEquals(0, $product->fresh()->catalog_group_sort);
        $this->assertFalse((bool) $product->fresh()->active);
        $this->assertFalse($product->fresh()->visible_to_partners);
        $this->assertEquals(0, $color->fresh()->sort_order);
        $this->assertFalse((bool) $color->fresh()->active);
        $this->assertNull($sku->fresh()->size_id);
        $this->assertFalse((bool) $sku->fresh()->active);
        $this->assertDatabaseCount('sizes', 1);
        $this->assertDatabaseCount('size_ranges', 1);
        $this->assertDatabaseCount('products', 1);
        $this->assertDatabaseCount('skus', 1);
    }

    public function test_explicit_image_marker_deletes_all_and_only_the_target_colors_references(): void
    {
        [$page, $product, $color] = $this->patchFixture();
        $otherColor = Color::create(['product_id' => $product->id, 'code' => '02', 'name_hu' => 'NAVY']);
        $otherProduct = Product::create(['model_code' => 'OTHER', 'name_hu' => 'Other',
            'season_id' => $product->season_id, 'brand_id' => $product->brand_id,
            'order_sheet_type_id' => $product->order_sheet_type_id, 'item_main_group_id' => $product->item_main_group_id]);
        $otherModelColor = Color::create(['product_id' => $otherProduct->id, 'code' => '01', 'name_hu' => 'BLACK']);
        foreach ([[$product, $color], [$product, $color], [$product, $otherColor], [$otherProduct, $otherModelColor]] as $i => [$owner, $target]) {
            ColorImage::create(['product_id' => $owner->id, 'color_id' => $target->id,
                'image_url' => 'color-images/photo-'.$i.'.jpg', 'active' => true]);
        }
        $rows = [['model_code' => 'PATCH', 'color_code' => '01', 'image_url' => ' !!! ']];
        $this->assertSame([], $page->validateProductRows([['model_code' => 'PATCH']], $rows));
        $page->importColorRows($rows);
        $this->assertSame(2, $page->statistics['Színképhivatkozások törölve']);
        $this->assertDatabaseCount('color_images', 2);
        $this->assertDatabaseHas('color_images', ['color_id' => $otherColor->id]);
        $this->assertDatabaseHas('color_images', ['color_id' => $otherModelColor->id]);
        $this->assertDatabaseHas('colors', ['id' => $color->id, 'name_hu' => 'BLACK']);
        $page->importColorRows($rows);
        $this->assertSame(0, $page->statistics['Színképhivatkozások törölve']);
    }

    #[DataProvider('requiredMarkerFields')]
    public function test_markers_in_required_fields_reject_the_model_before_any_updates(string $sheet, string $field): void
    {
        [$page, $product, $color, $sku] = $this->patchFixture();
        $rows = [
            'products' => [['model_code' => 'PATCH']],
            'colors' => [['model_code' => 'PATCH', 'color_code' => '01']],
            'skus' => [['model_code' => 'PATCH', 'color_code' => '01', 'sku_code' => 'PATCH-S']],
        ];
        $rows[$sheet][0][$field] = '!!!';
        $errors = $page->validateProductRows($rows['products'], $rows['colors'], $rows['skus']);
        $this->assertStringContainsString($field.' mezőben a !!! nem használható', implode(' ', $errors));
        $page->importProductRows($rows['products']);
        $page->importColorRows($rows['colors']);
        $page->importSkuRows($rows['skus']);
        $this->assertSame('Original', $product->fresh()->name_hu);
        $this->assertSame('BLACK', $color->fresh()->name_hu);
        $this->assertSame('Original SKU', $sku->fresh()->sku_name);
    }

    public static function requiredMarkerFields(): array
    {
        return [
            ['products', 'name_hu'], ['products', 'season_code'], ['products', 'brand_code'],
            ['products', 'order_sheet_type_code'], ['products', 'item_main_group_code'],
            ['products', 'active'], ['products', 'visible_to_partners'], ['products', 'catalog_group_sort'],
            ['colors', 'name_hu'], ['colors', 'sort_order'], ['colors', 'active'],
            ['skus', 'sku_name'], ['skus', 'type'], ['skus', 'active'],
        ];
    }

    public function test_blank_new_product_still_requires_name_and_reference_codes(): void
    {
        $this->createProductReferences();
        $page = $this->importPage();
        $errors = $page->validateProductRows([['model_code' => 'NEW', 'name_hu' => '', 'season_code' => null]]);
        $this->assertStringContainsString('hiányzó name_hu', implode(' ', $errors));
        $this->assertStringContainsString('season_code: hiányzó érték', implode(' ', $errors));
        $page->importProductRows([['model_code' => 'NEW']]);
        $this->assertDatabaseCount('products', 0);
    }

    public function test_new_records_keep_defaults_while_existing_assortment_blank_quantity_is_unchanged(): void
    {
        [$page, $product, $color, $sku] = $this->patchFixture();
        $products = [['model_code' => 'PATCH']];
        $colors = [['model_code' => 'PATCH', 'color_code' => '01']];
        $skus = [['model_code' => 'PATCH', 'color_code' => '01', 'sku_code' => 'PATCH-S'],
            ['model_code' => 'PATCH', 'color_code' => '01', 'sku_code' => 'PACK', 'sku_name' => 'Pack', 'type' => 'assortment', 'active' => '']];
        $this->assertSame([], $page->validateProductRows($products, $colors, $skus));
        $page->importSkuRows($skus);
        $pack = Sku::where('sku_code', 'PACK')->sole();
        $this->assertTrue((bool) $pack->active);
        $this->assertNull($pack->size_id);
        $assortments = [['model_code' => 'PATCH', 'color_code' => '01',
            'assortment_sku_code' => 'PACK', 'component_sku_code' => 'PATCH-S', 'quantity' => 6]];
        $page->importAssortmentRows($assortments);
        $assortments[0]['quantity'] = '';
        $this->assertSame([], $page->validateProductRows($products, $colors, $skus, $assortments));
        $page->importAssortmentRows($assortments);
        $this->assertDatabaseHas('item_assortments', ['assortment_sku_id' => $pack->id, 'quantity' => 6]);
        $assortments[0]['quantity'] = '!!!';
        $this->assertStringContainsString('quantity mezőben a !!! nem használható', implode(' ', $page->validateProductRows($products, $colors, $skus, $assortments)));
    }

    private function patchFixture(): array
    {
        $this->createProductReferences();
        SizeRange::create(['code' => 'RANGE', 'name_hu' => 'Range']);
        Size::create(['code' => 'S']);
        $page = $this->importPage();
        $page->importProductRows([['model_code' => 'PATCH', 'name_hu' => 'Original', 'season_code' => 'S01',
            'brand_code' => 'BR', 'order_sheet_type_code' => 'STD', 'item_main_group_code' => 'TST',
            'size_range_code' => 'RANGE', 'catalog_group_name_hu' => 'CATALOG', 'catalog_group_sort' => 30,
            'catalog_sort' => 40, 'catalog_page' => 12, 'material_composition' => 'Cotton', 'exclusivity' => 'Exclusive',
            'promised_delivery_date' => '2027-01-15', 'active' => 1, 'visible_to_partners' => 1]]);
        $page->importColorRows([['model_code' => 'PATCH', 'color_code' => '01', 'name_hu' => 'BLACK', 'sort_order' => 9, 'active' => 1]]);
        $page->importSkuRows([['model_code' => 'PATCH', 'color_code' => '01', 'size_code' => 'S',
            'sku_code' => 'PATCH-S', 'sku_name' => 'Original SKU', 'type' => 'normal', 'active' => 1]]);

        return [$page, Product::where('model_code', 'PATCH')->sole(), Color::sole(), Sku::sole()];
    }

    public function test_generated_xlsx_template_round_trip_preserves_blanks_and_applies_clear_markers_and_excel_false(): void
    {
        [$page, $product, $color, $sku] = $this->patchFixture();
        ColorImage::create(['product_id' => $product->id, 'color_id' => $color->id,
            'image_url' => 'color-images/round-trip.jpg']);
        $path = tempnam(sys_get_temp_dir(), 'product-patch-');
        $book = null;
        try {
            file_put_contents($path, Excel::raw(new AdminImportTemplate(AdminImportTemplate::PRODUCTS), \Maatwebsite\Excel\Excel::XLSX));
            $book = IOFactory::load($path);
            foreach ([
                'products' => ['model_code' => 'PATCH', 'catalog_page' => '!!!', 'active' => false, 'catalog_group_sort' => 0],
                'colors' => ['model_code' => 'PATCH', 'color_code' => '01', 'image_url' => '!!!'],
                'skus' => ['model_code' => 'PATCH', 'color_code' => '01', 'sku_code' => 'PATCH-S', 'size_code' => '!!!'],
            ] as $sheetName => $values) {
                $sheet = $book->getSheetByName($sheetName);
                foreach ($sheet->getRowIterator(1, 1)->current()->getCellIterator() as $cell) {
                    $header = $cell->getValue();
                    if (array_key_exists($header, $values)) {
                        $sheet->setCellValueExplicit($cell->getColumn().'2', $values[$header],
                            is_bool($values[$header]) ? DataType::TYPE_BOOL : (is_int($values[$header]) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING));
                    }
                }
            }
            IOFactory::createWriter($book, 'Xlsx')->save($path);
            $page->data = ['file' => new UploadedFile($path, 'patch.xlsx', null, null, true)];
            $page->import();
            $this->assertSame([], $page->validationErrors);
            $this->assertSame('Sikeres', $page->statistics['Import státusz']);
            $this->assertSame('Original', $product->fresh()->name_hu);
            $this->assertSame('Exclusive', $product->fresh()->exclusivity);
            $this->assertSame('Cotton', $product->fresh()->material_composition);
            $this->assertEquals(40, $product->fresh()->catalog_sort);
            $this->assertEquals(0, $product->fresh()->catalog_group_sort);
            $this->assertFalse((bool) $product->fresh()->active);
            $this->assertNull($product->fresh()->catalog_page);
            $this->assertSame('BLACK', $color->fresh()->name_hu);
            $this->assertSame('Original SKU', $sku->fresh()->sku_name);
            $this->assertNull($sku->fresh()->size_id);
            $this->assertDatabaseCount('color_images', 0);
        } finally {
            $book?->disconnectWorksheets();
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function createProductReferences(): void
    {
        $timestamps = [
            'created_at' => now(),
            'updated_at' => now(),
        ];

        DB::table('seasons')->insert([
            'name' => 'Teszt szezon',
            'code' => 'S01',
            ...$timestamps,
        ]);
        DB::table('brands')->insert([
            'name' => 'Teszt márka',
            'code' => 'BR',
            ...$timestamps,
        ]);
        DB::table('order_sheet_types')->insert([
            'name' => 'Teszt rendelőlap',
            'code' => 'STD',
            ...$timestamps,
        ]);
        DB::table('item_main_groups')->insert([
            'name' => 'Teszt főcsoport',
            'code' => 'TST',
            ...$timestamps,
        ]);
    }
}
