<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Catalog deletion guards require MySQL/MariaDB or SQLite.');
        }

        // Never allow an SKU deletion (including a parent cascade) to erase order history.
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropForeign(['sku_id']);
            $table->foreign('sku_id')->references('id')->on('skus')->restrictOnDelete();
        });

        foreach (['products', 'colors', 'skus'] as $table) {
            $this->createGuard($table, $driver);
        }
    }

    private function createGuard(string $table, string $driver): void
    {
        // Check the ancestor explicitly: MySQL does not fire child triggers on FK cascades.
        $visible = $table === 'products'
            ? 'COALESCE(OLD.visible_to_partners, 0) = 1'
            : 'EXISTS (SELECT 1 FROM products p WHERE p.id = OLD.product_id AND p.visible_to_partners = 1)';
        $skuScope = match ($table) {
            'products' => 's.product_id = OLD.id',
            'colors' => 's.color_id = OLD.id',
            'skus' => 's.id = OLD.id',
        };
        $ordered = "EXISTS (SELECT 1 FROM order_items oi JOIN skus s ON s.id = oi.sku_id WHERE {$skuScope})";
        $component = "EXISTS (SELECT 1 FROM item_assortments ia JOIN order_items oi ON oi.sku_id = ia.assortment_sku_id JOIN skus s ON s.id = ia.component_sku_id WHERE {$skuScope})";
        $condition = "({$visible}) OR ({$ordered}) OR ({$component})";
        $name = 'catalog_'.$table.'_delete_guard';
        DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
        if ($driver === 'mysql') {
            DB::unprepared("CREATE TRIGGER {$name} BEFORE DELETE ON {$table} FOR EACH ROW
                BEGIN
                    IF {$condition} THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CATALOG_DELETE_BLOCKED: ordered item or partner-visible model';
                    END IF;
                END");
        } else {
            DB::unprepared("CREATE TRIGGER {$name} BEFORE DELETE ON {$table} FOR EACH ROW WHEN {$condition}
                BEGIN SELECT RAISE(ABORT, 'CATALOG_DELETE_BLOCKED: ordered item or partner-visible model'); END");
        }
    }

    public function down(): void
    {
        foreach (['products', 'colors', 'skus'] as $table) {
            DB::unprepared('DROP TRIGGER IF EXISTS catalog_'.$table.'_delete_guard');
        }
        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropForeign(['sku_id']);
            $table->foreign('sku_id')->references('id')->on('skus')->cascadeOnDelete();
        });
    }
};
