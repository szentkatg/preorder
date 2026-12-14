<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DatabaseMigrationTest extends TestCase
{
    public function test_fresh_database_schema_can_be_built(): void
    {
        if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('The pdo_sqlite extension is required.');
        }

        $this->artisan('migrate:fresh', [
            '--database' => 'sqlite',
            '--force' => true,
        ])->assertExitCode(0);

        $this->assertTrue(Schema::hasColumns('item_main_groups', [
            'code',
            'name',
            'active',
        ]));
        $this->assertTrue(Schema::hasTable('size_ranges'));
        $this->assertTrue(Schema::hasTable('size_range_items'));
        $this->assertTrue(Schema::hasColumn('partners', 'sales_rep_erp_partner_code'));
        $this->assertFalse(Schema::hasColumn('products', 'serial_number'));
        $this->assertTrue(Schema::hasColumn('products', 'material_composition'));
        $this->assertFalse(Schema::hasColumn('products', 'name_en'));
        $this->assertFalse(Schema::hasColumn('products', 'catalog_group_name_en'));
        $this->assertFalse(Schema::hasColumn('colors', 'name_en'));
        $this->assertTrue(Schema::hasColumns('products', ['previous_season_product_id', 'previous_season_match_override']));
        $this->assertTrue(Schema::hasColumns('pricing_calculation_rows', ['source_retail_row_id', 'source_retail_price', 'retail_exchange_rate']));
        $this->assertTrue(Schema::hasColumns('pricing_calculation_rows', ['source_wholesale_row_id', 'distributor_discount_percent']));
        $this->assertTrue(Schema::hasColumn('price_lists', 'source_wholesale_price_list_id'));
        $this->assertTrue(Schema::hasColumn('price_lists', 'source_retail_price_list_id'));
        $this->assertTrue(Schema::hasColumn('pricing_calculation_rows', 'outlet_discount_percent'));
        $this->assertTrue(Schema::hasColumn('suppliers', 'country_code'));
        $this->assertTrue(Schema::hasColumn('skus', 'sku_name'));
        $this->assertTrue(Schema::hasColumn('price_list_items', 'product_id'));
        $this->assertTrue(Schema::hasColumn('price_list_items', 'season_id'));
        $this->assertFalse(Schema::hasColumn('price_lists', 'season_id'));
        $this->assertFalse(Schema::hasColumn('price_list_items', 'sku_id'));
        $this->assertTrue(Schema::hasColumn('order_import_logs', 'partner_user_id'));
        $this->assertTrue(Schema::hasTable('roles'));
        $this->assertTrue(Schema::hasColumns('admin_column_presets', ['user_id', 'table_key', 'name', 'name_key', 'notes', 'settings']));
        $this->assertTrue(Schema::hasTable('permissions'));
        $this->assertTrue(Schema::hasTable('model_has_roles'));
        $this->assertTrue(Schema::hasTable('model_has_permissions'));
        $this->assertTrue(Schema::hasTable('role_has_permissions'));
        $this->assertTrue(Schema::hasTable('order_types'));
        $this->assertTrue(Schema::hasColumns('partner_user_address_grants', ['partner_user_id', 'partner_address_id']));
        $this->assertTrue(Schema::hasColumns('order_reference_counters', ['prefix', 'last_number']));
        $this->assertTrue(Schema::hasColumns('order_reference_changes', ['order_id', 'partner_id', 'old_reference', 'new_reference']));
        $this->assertTrue(Schema::hasColumns('sku_replacements', ['season_id', 'old_sku_code', 'new_sku_code']));
        $this->assertTrue(Schema::hasTable('order_share_links'));
        $this->assertTrue(Schema::hasColumns('erp_order_api_settings', ['is_enabled', 'endpoint_url', 'authorization_header', 'revision']));
        $this->assertTrue(Schema::hasColumns('erp_order_api_attempts', ['order_id', 'request_id', 'payload_hash', 'status', 'http_status', 'erp_sordid', 'resend_confirmed']));
        $this->assertFalse((bool) DB::table('erp_order_api_settings')->where('id', 1)->value('is_enabled'));
        $this->assertTrue(Schema::hasColumns('order_status_logs', ['order_id', 'reference_number', 'partner_user_id', 'ip_address',
            'event', 'source', 'from_status', 'to_status', 'occurred_at', 'email_requested', 'email_status']));
        $this->assertTrue(Schema::hasColumns('login_logs', ['guard', 'user_id', 'user_name', 'user_email', 'ip_address', 'logged_in_at']));
        $this->assertTrue(Schema::hasTable('pricing_projects'));
        $this->assertTrue(Schema::hasColumns('pricing_projects', ['closed_at', 'closed_by']));
        $this->assertTrue(Schema::hasTable('pricing_project_publications'));
        $this->assertTrue(Schema::hasTable('pricing_parameters'));
        $this->assertTrue(Schema::hasColumn('pricing_parameters', 'material_composition'));
        $this->assertTrue(Schema::hasColumns('pricing_project_products', ['pricing_project_id', 'product_id']));
        $this->assertTrue(Schema::hasTable('pricing_rounding_rules'));
        $this->assertTrue(Schema::hasTable('pricing_calculation_rows'));
        $this->assertTrue(Schema::hasTable('pricing_calculation_errors'));
        $this->assertTrue(Schema::hasTable('admin_ui_preferences'));
        $this->assertTrue(Schema::hasColumns('partnerpool', ['brand_codes', 'order_sheet_type_codes', 'address_type']));
        $this->assertTrue(Schema::hasColumns('admin_ui_preferences', [
            'user_id',
            'preference_key',
            'value',
        ]));
        $this->assertTrue(Schema::hasColumns('pricing_calculation_rows', [
            'product_purchase_price_id',
            'supplier_id',
            'purchase_currency_id',
            'purchase_price',
            'exchange_rate',
            'shipping_cost_percent',
            'customs_percent',
            'candidate_count',
            'calculation_snapshot',
            'base_price',
            'multiplier',
            'unrounded_price',
            'pricing_rounding_rule_id',
            'retained_price',
            'requires_review',
        ]));
        $this->assertTrue(Schema::hasColumns('pricing_calculation_errors', [
            'run_id',
            'pricing_project_id',
            'price_type',
            'product_id',
            'color_id',
            'product_purchase_price_id',
            'supplier_id',
            'severity',
            'message',
            'context',
        ]));
        $this->assertTrue(Schema::hasColumns('orders', [
            'reference_number',
            'order_type_id',
            'sordid',
        ]));
        $this->assertTrue(Schema::hasColumns('order_types', [
            'code',
            'name',
            'include_in_supplier_order',
            'active',
        ]));
        $this->assertTrue(Schema::hasColumns('order_share_links', [
            'order_id',
            'token',
            'price_list_id',
            'created_by_partner_user_id',
            'expires_at',
            'last_accessed_at',
            'revoked_at',
        ]));
        $this->assertSame(5, DB::table('order_types')->count());
        $this->assertTrue(
            (bool) DB::table('order_types')
                ->where('code', 'VRELO')
                ->value('include_in_supplier_order')
        );
        $this->assertFalse(
            (bool) DB::table('order_types')
                ->where('code', 'TSTOCK')
                ->value('include_in_supplier_order')
        );

        $user = User::factory()->create();
        $role = Role::create([
            'name' => 'migration_test_admin',
            'guard_name' => 'web',
        ]);

        $user->assignRole($role);

        $this->assertTrue($user->hasRole('migration_test_admin'));
    }
}
