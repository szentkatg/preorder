<?php

namespace Tests\Feature\Admin;

use App\Exports\AdminTableExport;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Tables\Actions\CompactOrderViewAction;
use App\Models\Brand;
use App\Models\Color;
use App\Models\Currency;
use App\Models\ItemAssortment;
use App\Models\ItemMainGroup;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderSheetType;
use App\Models\Partner;
use App\Models\PartnerAddress;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\Season;
use App\Models\Sku;
use App\Models\User;
use App\Services\Orders\OrderTotalsQuery;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OrderListTotalsTest extends TestCase
{
    use RefreshDatabase;

    private array $orders;

    private Sku $piece;

    private Sku $pack;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('test', 8))]);
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $season = Season::create(['code' => 'S27', 'name' => 'Summer']);
        $brand = Brand::create(['code' => 'HT', 'name' => 'Brand']);
        $sheet = OrderSheetType::create(['code' => 'B', 'name' => 'Bags']);
        $currency = Currency::create(['code' => 'HUF', 'name' => 'Forint']);
        $list = PriceList::create(['code' => 'WHOLE', 'name' => 'Wholesale', 'type' => 'wholesale', 'currency_id' => $currency->id]);
        $partner = Partner::create(['erp_partner_code' => 'P001', 'name' => 'Partner']);
        $address = PartnerAddress::create(['partner_id' => $partner->id, 'addrid' => '18', 'name' => 'Shop']);
        $group = ItemMainGroup::create(['code' => 'B01', 'name' => 'Bags']);
        $product = Product::create(['season_id' => $season->id, 'brand_id' => $brand->id, 'order_sheet_type_id' => $sheet->id,
            'item_main_group_id' => $group->id, 'model_code' => 'B01S27', 'name_hu' => 'Bag', 'visible_to_partners' => false]);
        $color = Color::create(['product_id' => $product->id, 'code' => '01', 'name_hu' => 'Black']);
        foreach (['piece', 'second', 'pack', 'empty-pack'] as $name) {
            $skus[$name] = Sku::create(['product_id' => $product->id, 'color_id' => $color->id, 'sku_code' => strtoupper($name),
                'sku_name' => $name, 'type' => str_contains($name, 'pack') ? 'assortment' : 'piece']);
        }
        $this->piece = $skus['piece'];
        $this->pack = $skus['pack'];
        foreach (['piece' => 3, 'second' => 2] as $name => $quantity) {
            ItemAssortment::create(['product_id' => $product->id, 'color_id' => $color->id,
                'assortment_sku_id' => $this->pack->id, 'component_sku_id' => $skus[$name]->id, 'quantity' => $quantity]);
        }
        foreach (['mixed', 'piece', 'empty'] as $name) {
            $this->orders[$name] = Order::create(['season_id' => $season->id, 'brand_id' => $brand->id, 'order_sheet_type_id' => $sheet->id,
                'partner_id' => $partner->id, 'partner_address_id' => $address->id, 'reference_number' => 'ADMIN-'.$name,
                'price_list_id' => $list->id, 'currency_id' => $currency->id, 'status' => 'draft']);
        }
        foreach ([['mixed', 'piece', 4, 200], ['mixed', 'pack', 2, 600], ['piece', 'piece', 1, 41.25], ['piece', 'empty-pack', 2, 18]] as [$name, $sku, $quantity, $value]) {
            OrderItem::create(['order_id' => $this->orders[$name]->id, 'sku_id' => $skus[$sku]->id,
                'quantity' => $quantity, 'unit_price' => $value / $quantity, 'line_total' => $value]);
        }
        // Current list prices must not replace the admin's stored line totals.
        PriceListItem::create(['price_list_id' => $list->id, 'season_id' => $season->id, 'product_id' => $product->id, 'net_price' => 99999]);
    }

    private function totals(Order $order): array
    {
        return [$order->total_ordered_units, $order->total_effective_quantity, $order->total_value];
    }

    public function test_record_links_are_small_direct_get_links_with_the_original_destinations(): void
    {
        $table = Livewire::test(ListOrders::class)->instance()->getTable();
        $order = $this->orders['mixed'];
        foreach (['view', 'edit'] as $name) {
            $action = clone $table->getAction($name);
            $action->record($order);
            $html = $action->toHtml();
            $this->assertStringContainsString('data-compact-order-link="'.$name.'"', $html);
            $this->assertStringContainsString('href="'.e(OrderResource::getUrl($name, ['record' => $order])).'"', $html);
            $this->assertStringNotContainsString('wire:click', $html);
            $this->assertStringNotContainsString('<svg', $html);
            $this->assertLessThan(500, strlen($html));
        }
        $this->assertNull($table->getRecordAction($order));
        $this->assertSame(OrderResource::getUrl('view', ['record' => $order]), $table->getRecordUrl($order));
        $this->assertSame(100, $table->getDefaultPaginationPageOption());
    }

    #[DataProvider('recordLinkPermissions')]
    public function test_compact_links_and_row_destination_respect_each_record_policy(bool $view, bool $edit): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('orders_test', 'web'));
        foreach (['ViewAny:Order', ...($view ? ['View:Order'] : []), ...($edit ? ['Update:Order'] : [])] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user, 'web');
        $page = Livewire::test(ListOrders::class)->assertSuccessful();
        $order = $this->orders['mixed'];
        $table = $page->instance()->getTable();
        foreach (['view' => $view, 'edit' => $edit] as $name => $allowed) {
            $action = clone $table->getAction($name);
            $action->record($order);
            $this->assertSame(! $allowed, $action->isHidden());
            if (! $allowed) {
                $this->assertSame('', $action->toHtml());
            }
        }
        $destination = $view ? 'view' : ($edit ? 'edit' : null);
        $this->assertSame($destination ? OrderResource::getUrl($destination, ['record' => $order]) : null, $table->getRecordUrl($order));
    }

    public static function recordLinkPermissions(): array
    {
        return ['view only' => [true, false], 'edit only' => [false, true], 'neither' => [false, false]];
    }

    public function test_compact_link_escapes_text_and_disabled_links_use_the_standard_renderer(): void
    {
        $table = Livewire::test(ListOrders::class)->instance()->getTable();
        $action = clone $table->getAction('view');
        $this->assertInstanceOf(CompactOrderViewAction::class, $action);
        $action->record($this->orders['mixed'])->label('<img src=x onerror=alert(1)>');
        $this->assertStringNotContainsString('<img', $action->toHtml());
        $this->assertStringContainsString('&lt;img', $action->toHtml());
        $action->disabled();
        $this->assertStringNotContainsString('data-compact-order-link=', $action->toHtml());
        $this->assertStringNotContainsString('href=', $action->toHtml());
    }

    public function test_projected_totals_equal_existing_accessors_without_loading_any_items_or_skus(): void
    {
        $baseline = Order::orderBy('id')->get()->mapWithKeys(fn (Order $order) => [$order->id => $this->totals($order)])->all();
        $queries = [];
        DB::listen(function ($event) use (&$queries): void {
            $queries[] = $event->sql;
        });
        $orders = Order::withAdminTotals()->orderBy('id')->get();
        foreach ($orders as $order) {
            $this->assertSame($baseline[$order->id], $this->totals($order));
            $this->assertFalse($order->relationLoaded('items'));
        }
        $this->assertCount(1, $queries);
        $this->assertSame([6, 14, 800.0], $this->totals($orders->firstWhere('id', $this->orders['mixed']->id)));
        $this->assertSame([3, 3, 59.25], $this->totals($orders->firstWhere('id', $this->orders['piece']->id)));
        $this->assertSame([0, 0, 0.0], $this->totals($orders->firstWhere('id', $this->orders['empty']->id)));
    }

    public function test_non_positive_pack_contents_keep_the_existing_piece_quantity_fallback(): void
    {
        foreach ([0, -2] as $quantity) {
            DB::table('item_assortments')->update(['quantity' => $quantity]);
            $original = $this->orders['mixed']->fresh();
            $projected = Order::withAdminTotals()->findOrFail($original->id);
            $this->assertSame(6, $original->total_effective_quantity);
            $this->assertSame($this->totals($original), $this->totals($projected));
            $scalar = Order::query()->whereKey($original->id)
                ->selectSub(OrderTotalsQuery::forColumn('total_effective_quantity'), 'projected')->firstOrFail();
            $this->assertSame(6, (int) $scalar->getAttribute('projected'));
        }
    }

    public function test_many_orders_still_use_one_query_for_all_three_totals(): void
    {
        for ($index = 0; $index < 30; $index++) {
            $order = $this->orders['mixed']->replicate();
            $order->reference_number = 'SPEED-'.$index;
            $order->save();
            OrderItem::create(['order_id' => $order->id, 'sku_id' => $this->pack->id, 'quantity' => 2, 'unit_price' => 300, 'line_total' => 600]);
        }
        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });
        foreach (Order::withAdminTotals()->get() as $order) {
            $this->totals($order);
        }
        $this->assertSame(1, $count);
    }

    public function test_list_filters_sorting_and_pagination_use_the_same_totals(): void
    {
        $page = Livewire::test(ListOrders::class)->assertSuccessful();
        foreach (['total_ordered_units' => 6, 'total_effective_quantity' => 14, 'total_value' => 800] as $column => $value) {
            $page->searchTableColumns([$column => (string) $value])->assertCountTableRecords(1)
                ->assertCanSeeTableRecords([$this->orders['mixed']])->assertCanNotSeeTableRecords([$this->orders['piece'], $this->orders['empty']]);
            $page->searchTableColumns([])->sortTable($column, 'asc')
                ->assertCanSeeTableRecords([$this->orders['empty'], $this->orders['piece'], $this->orders['mixed']], inOrder: true);
            $page->sortTable($column, 'desc')
                ->assertCanSeeTableRecords([$this->orders['mixed'], $this->orders['piece'], $this->orders['empty']], inOrder: true);
        }
        $page->searchTableColumns(['total_value' => '59.25'])->assertCountTableRecords(1)->assertCanSeeTableRecords([$this->orders['piece']]);
        $page->searchTableColumns(['total_value' => 'invalid'])->assertCountTableRecords(0);
        $page->searchTableColumns(['reference_number' => 'ADMIN-mixed']);
        $this->assertSame(14, $page->instance()->getTableRecords()->first()->total_effective_quantity);
        $this->assertFalse($page->instance()->getTableRecords()->first()->relationLoaded('items'));
    }

    public function test_export_uses_projected_stored_values_without_per_item_queries(): void
    {
        $page = Livewire::test(ListOrders::class)->searchTableColumns(['reference_number' => 'ADMIN-mixed']);
        $query = $page->instance()->getTableQueryForExport();
        $columns = array_map(fn ($name) => $page->instance()->getTable()->getColumn($name), OrderTotalsQuery::COLUMNS);
        $export = new AdminTableExport($query, $columns);
        $count = 0;
        DB::listen(function ($event) use (&$count): void {
            if (preg_match('/from\s+["`]?(?:order_items|skus|item_assortments)/i', $event->sql)) {
                $count++;
            }
        });
        $record = $export->query()->sole();
        $this->assertSame([6, 14, 800.0], $export->map($record));
        $this->assertSame(1, $count);
        $this->assertFalse($record->relationLoaded('items'));
        $path = tempnam(sys_get_temp_dir(), 'admin-order-totals-');
        $previousBinder = Cell::getValueBinder();
        try {
            file_put_contents($path, Excel::raw($export, ExcelWriter::XLSX));
            Cell::setValueBinder(new DefaultValueBinder);
            $book = IOFactory::load($path);
            $this->assertEquals([6, 14, 800.0], $book->getActiveSheet()->rangeToArray('A2:C2', null, true, false)[0]);
            foreach (['A2', 'B2', 'C2'] as $cell) {
                $this->assertSame(DataType::TYPE_NUMERIC, $book->getActiveSheet()->getCell($cell)->getDataType());
            }
            $book->disconnectWorksheets();
        } finally {
            Cell::setValueBinder($previousBinder);
            @unlink($path);
        }
    }

    public function test_totals_are_fresh_after_bulk_item_updates_and_new_query_keeps_its_original_selection(): void
    {
        Order::withAdminTotals()->findOrFail($this->orders['mixed']->id);
        DB::table('order_items')->where('order_id', $this->orders['mixed']->id)->where('sku_id', $this->piece->id)->update(['quantity' => 7, 'line_total' => 350]);
        $order = Order::select(['orders.id', 'orders.reference_number'])->withAdminTotals()->findOrFail($this->orders['mixed']->id);
        $this->assertSame('ADMIN-mixed', $order->reference_number);
        $this->assertSame([9, 17, 950.0], $this->totals($order));
        $this->assertArrayNotHasKey('status', $order->getAttributes());
    }
}
