<?php

namespace Tests\Unit;

use DomainException;
use PDO;
use PHPUnit\Framework\TestCase;

class ModelOrderRecoveryTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (! defined('PREORDER_DEPLOY_LIBRARY_ONLY')) {
            define('PREORDER_DEPLOY_LIBRARY_ONLY', true);
        }
        if (! defined('PREORDER_RECOVERY_LIBRARY_ONLY')) {
            define('PREORDER_RECOVERY_LIBRARY_ONLY', true);
        }
        require_once dirname(__DIR__, 2).'/infrastructure/scripts/preorder-release.php';
        require_once dirname(__DIR__, 2).'/infrastructure/scripts/recover-model-order-lines.php';
    }

    private function database(bool $target): PDO
    {
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach (['seasons' => 'code TEXT', 'brands' => 'code TEXT', 'order_sheet_types' => 'code TEXT',
            'partners' => 'erp_partner_code TEXT', 'partner_addresses' => 'addrid TEXT',
            'currencies' => 'code TEXT', 'price_lists' => 'code TEXT', 'order_types' => 'code TEXT',
            'products' => 'model_code TEXT,name_hu TEXT,active INT,visible_to_partners INT,season_id INT,brand_id INT,order_sheet_type_id INT',
            'colors' => 'code TEXT,name_hu TEXT', 'sizes' => 'code TEXT',
            'skus' => 'sku_code TEXT,type TEXT,product_id INT,color_id INT,size_id INT',
            'orders' => 'season_id INT,partner_id INT,partner_address_id INT,brand_id INT,order_sheet_type_id INT,order_type_id INT,currency_id INT,price_list_id INT,reference_number TEXT,status TEXT',
            'order_items' => 'order_id INT,sku_id INT,quantity INT,unit_price TEXT,line_total TEXT,created_at TEXT,updated_at TEXT,UNIQUE(order_id,sku_id)',
        ] as $table => $fields) {
            $db->exec('CREATE TABLE '.$table.' (id INTEGER PRIMARY KEY AUTOINCREMENT,'.$fields.')');
        }
        $offset = $target ? 100 : 0;
        $id = $offset + 1;
        foreach (['seasons' => 'W27', 'brands' => 'HT', 'order_sheet_types' => 'B', 'partners' => 'P001',
            'partner_addresses' => '123', 'currencies' => 'HUF', 'price_lists' => 'Wholesale_HU', 'order_types' => 'VRELO'] as $table => $code) {
            $db->prepare('INSERT INTO '.$table.' VALUES (?,?)')->execute([$id, $code]);
        }
        $db->prepare('INSERT INTO products VALUES (?,?,?,?,?,?,?,?)')->execute([$id, 'A19001W27', 'AUSTIN', 1, 1, $id, $id, $id]);
        $db->prepare('INSERT INTO sizes VALUES (?,?)')->execute([$id, 'ONE SIZE']);
        foreach (['01' => 'NEON', '02' => 'BLACK'] as $code => $name) {
            $sku = $offset + (int) $code;
            $db->prepare('INSERT INTO colors VALUES (?,?,?)')->execute([$sku, $code, $name]);
            $db->prepare('INSERT INTO skus VALUES (?,?,?,?,?,?)')->execute([$sku, 'A19001W27'.$code.($target ? '.ONE SIZE' : ''), 'normal', $id, $sku, $id]);
        }
        $db->prepare('INSERT INTO orders VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([$id, $id, $id, $id, $id, $id, $id, $id, $id, 'LEGACY-1', 'submitted']);
        if (! $target) {
            foreach ([1 => 101, 2 => 150] as $sku => $quantity) {
                $db->prepare('INSERT INTO order_items (order_id,sku_id,quantity,unit_price,line_total,created_at,updated_at) VALUES (?,?,?,?,?,?,?)')
                    ->execute([$id, $sku, $quantity, '5.00', number_format($quantity * 5, 2, '.', ''), '2026-10-01', '2026-10-02']);
            }
        }

        return $db;
    }

    public function test_read_only_plan_maps_business_keys_and_recreated_skus_not_numeric_ids(): void
    {
        $source = $this->database(false);
        $target = $this->database(true);
        $plan = recoveryPlan($source, $target);
        self::assertTrue($plan['can_apply']);
        self::assertSame(['01 - NEON' => 101, '02 - BLACK' => 150], $plan['colors']);
        self::assertCount(2, $plan['missing']);
        self::assertSame(101, $plan['missing'][0]['order_id']);
        self::assertSame([101, 102], array_column($plan['missing'], 'sku_id'));
        self::assertSame(0, (int) $target->query('SELECT COUNT(*) FROM order_items')->fetchColumn());
    }

    public function test_insert_restores_exact_quantities_prices_dates_and_is_idempotent(): void
    {
        $source = $this->database(false);
        $target = $this->database(true);
        $headers = recoveryRows($target, 'SELECT * FROM orders');
        $plan = recoveryPlan($source, $target);
        $target->beginTransaction();
        self::assertCount(2, recoveryInsert($target, $plan));
        $target->commit();
        $after = recoveryPlan($source, $target);
        self::assertTrue($after['can_apply']);
        self::assertSame([], $after['missing']);
        self::assertCount(2, $after['identical']);
        self::assertSame(251, (int) $target->query('SELECT SUM(quantity) FROM order_items')->fetchColumn());
        self::assertSame('1255.00', number_format((float) $target->query('SELECT SUM(CAST(line_total AS REAL)) FROM order_items')->fetchColumn(), 2, '.', ''));
        self::assertSame('2026-10-01', $target->query('SELECT created_at FROM order_items LIMIT 1')->fetchColumn());
        self::assertSame($headers, recoveryRows($target, 'SELECT * FROM orders'));
    }

    public function test_different_existing_line_is_not_overwritten(): void
    {
        $source = $this->database(false);
        $target = $this->database(true);
        $target->exec("INSERT INTO order_items(order_id,sku_id,quantity,unit_price,line_total) VALUES (101,101,99,'5.00','495.00')");
        $plan = recoveryPlan($source, $target);
        self::assertFalse($plan['can_apply']);
        self::assertSame('different_existing_line', $plan['conflicts'][0]['reason']);
        $target->beginTransaction();
        $this->expectException(DomainException::class);
        recoveryInsert($target, $plan);
    }

    public function test_ambiguous_sku_and_currency_changes_block_recovery(): void
    {
        $source = $this->database(false);
        $target = $this->database(true);
        $target->exec("INSERT INTO skus VALUES(999,'DUPLICATE','normal',101,101,101)");
        self::assertFalse(recoveryPlan($source, $target)['can_apply']);
        $target->exec('DELETE FROM skus WHERE id=999');
        $target->exec("UPDATE currencies SET code='EUR'");
        $plan = recoveryPlan($source, $target);
        self::assertFalse($plan['can_apply']);
        self::assertSame('order_scope_mismatch:currency_code', $plan['conflicts'][0]['reason']);
    }

    public function test_unexpected_source_totals_cannot_be_applied(): void
    {
        $source = $this->database(false);
        $target = $this->database(true);
        $source->exec('UPDATE order_items SET quantity=151 WHERE sku_id=2');
        self::assertFalse(recoveryPlan($source, $target)['can_apply']);
    }
}
