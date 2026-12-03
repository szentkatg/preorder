<?php

use Dotenv\Dotenv;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

function recoveryRows(PDO $db, string $sql, array $parameters = []): array
{
    $query = $db->prepare($sql);
    $query->execute($parameters);

    return $query->fetchAll(PDO::FETCH_ASSOC);
}

function recoveryOrderKey(array $row): string
{
    return json_encode(array_map(fn ($key) => (string) ($row[$key] ?? ''),
        ['season_code', 'partner_code', 'addrid', 'brand_code', 'sheet_code', 'reference_number']), JSON_THROW_ON_ERROR);
}

function recoveryPlan(PDO $source, PDO $target): array
{
    $model = 'A19001W27';
    $products = 'SELECT p.id,p.model_code,p.name_hu,p.active,p.visible_to_partners,se.code season_code,b.code brand_code,ot.code sheet_code FROM products p JOIN seasons se ON se.id=p.season_id JOIN brands b ON b.id=p.brand_id JOIN order_sheet_types ot ON ot.id=p.order_sheet_type_id WHERE p.model_code=?';
    $sourceProduct = recoveryRows($source, $products, [$model]);
    $targetProduct = recoveryRows($target, $products, [$model]);
    syncGuard(count($sourceProduct) === 1 && count($targetProduct) === 1, 'Expected exactly one source and recreated target model');
    foreach (['season_code', 'brand_code', 'sheet_code'] as $field) {
        syncGuard($sourceProduct[0][$field] === $targetProduct[0][$field], 'Recreated model scope mismatch: '.$field);
    }
    $skuSql = 'SELECT s.id,s.sku_code,s.type,c.code color_code,c.name_hu color_name,sz.code size_code FROM skus s JOIN colors c ON c.id=s.color_id LEFT JOIN sizes sz ON sz.id=s.size_id WHERE s.product_id=? ORDER BY s.sku_code';
    $sourceSkus = recoveryRows($source, $skuSql, [$sourceProduct[0]['id']]);
    $targetSkus = recoveryRows($target, $skuSql, [$targetProduct[0]['id']]);
    $sourceSkuIndex = array_column($sourceSkus, null, 'id');
    $targetSkuIndex = array_column($targetSkus, null, 'sku_code');
    $orderSql = 'SELECT o.id,se.code season_code,p.erp_partner_code partner_code,pa.addrid,b.code brand_code,sh.code sheet_code,o.reference_number,ty.code order_type,cu.code currency_code,pl.code price_list_code,o.status FROM orders o JOIN seasons se ON se.id=o.season_id JOIN partners p ON p.id=o.partner_id JOIN partner_addresses pa ON pa.id=o.partner_address_id JOIN brands b ON b.id=o.brand_id JOIN order_sheet_types sh ON sh.id=o.order_sheet_type_id LEFT JOIN order_types ty ON ty.id=o.order_type_id LEFT JOIN currencies cu ON cu.id=o.currency_id LEFT JOIN price_lists pl ON pl.id=o.price_list_id WHERE se.code=? ORDER BY o.id';
    $sourceOrders = array_column(recoveryRows($source, $orderSql, [$sourceProduct[0]['season_code']]), null, 'id');
    $targetOrders = [];
    foreach (recoveryRows($target, $orderSql, [$targetProduct[0]['season_code']]) as $order) {
        $targetOrders[recoveryOrderKey($order)][] = $order;
    }
    $itemSql = 'SELECT oi.* FROM order_items oi JOIN skus s ON s.id=oi.sku_id WHERE s.product_id=? ORDER BY oi.order_id,oi.sku_id';
    $sourceItems = recoveryRows($source, $itemSql, [$sourceProduct[0]['id']]);
    $targetItems = recoveryRows($target, $itemSql, [$targetProduct[0]['id']]);
    $existing = [];
    foreach ($targetItems as $item) {
        $existing[$item['order_id'].'|'.$item['sku_id']] = $item;
    }
    $colors = [];
    $missing = [];
    $identical = [];
    $conflicts = [];
    foreach ($sourceItems as $item) {
        if ((int) $item['quantity'] <= 0) {
            continue;
        }
        $sku = $sourceSkuIndex[$item['sku_id']];
        $color = $sku['color_code'].' - '.$sku['color_name'];
        $colors[$color] = ($colors[$color] ?? 0) + (int) $item['quantity'];
        $sourceOrder = $sourceOrders[$item['order_id']] ?? null;
        $matches = $sourceOrder ? ($targetOrders[recoveryOrderKey($sourceOrder)] ?? []) : [];
        $targetSku = $targetSkuIndex[$sku['sku_code']] ?? null;
        if ($targetSku === null) {
            $equivalents = array_values(array_filter($targetSkus, fn ($candidate) => $candidate['type'] === $sku['type'] && $candidate['color_code'] === $sku['color_code']
                && $candidate['color_name'] === $sku['color_name'] && $candidate['size_code'] === $sku['size_code']));
            $targetSku = count($equivalents) === 1 ? $equivalents[0] : null;
        }
        $reason = count($matches) !== 1 ? 'missing_or_ambiguous_order' : (! $targetSku ? 'missing_sku' : null);
        if ($targetSku) {
            foreach (['type', 'color_code', 'color_name', 'size_code'] as $field) {
                if (($targetSku[$field] ?? null) !== ($sku[$field] ?? null)) {
                    $reason = 'sku_scope_mismatch:'.$field;
                }
            }
        }
        if (count($matches) === 1) {
            foreach (['order_type', 'currency_code', 'price_list_code'] as $field) {
                if ($matches[0][$field] !== $sourceOrder[$field]) {
                    $reason = 'order_scope_mismatch:'.$field;
                }
            }
        }
        if ($reason) {
            $conflicts[] = ['reference' => $sourceOrder['reference_number'] ?? null, 'sku' => $sku['sku_code'], 'reason' => $reason];

            continue;
        }
        $row = ['source_item_id' => $item['id'], 'source_order_id' => $item['order_id'], 'order_id' => $matches[0]['id'],
            'sku_id' => $targetSku['id'], 'sku_code' => $sku['sku_code'], 'target_sku_code' => $targetSku['sku_code'], 'reference' => $sourceOrder['reference_number'],
            'quantity' => (int) $item['quantity'], 'unit_price' => $item['unit_price'], 'line_total' => $item['line_total'],
            'created_at' => $item['created_at'], 'updated_at' => $item['updated_at']];
        $old = $existing[$row['order_id'].'|'.$row['sku_id']] ?? null;
        if ($old === null) {
            $missing[] = $row;
        } elseif ((int) $old['quantity'] === $row['quantity'] && $old['unit_price'] === $row['unit_price'] && $old['line_total'] === $row['line_total']) {
            $identical[] = $row;
        } else {
            $conflicts[] = ['reference' => $row['reference'], 'sku' => $row['sku_code'], 'reason' => 'different_existing_line'];
        }
    }
    ksort($colors);
    $totals = array_values($colors);
    sort($totals);
    $plan = ['model' => $model, 'source_product' => $sourceProduct[0], 'target_product' => $targetProduct[0], 'colors' => $colors,
        'source_skus' => $sourceSkus, 'target_skus' => $targetSkus, 'missing' => $missing, 'identical' => $identical,
        'conflicts' => $conflicts, 'target_existing_items' => $targetItems];
    $plan['hash'] = hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR));
    $plan['can_apply'] = $conflicts === [] && $totals === [101, 150];

    return $plan;
}

function recoveryInsert(PDO $target, array $plan): array
{
    syncGuard($target->inTransaction() && $plan['can_apply'], 'Recovery requires a transaction and an unambiguous validated plan');
    $insert = $target->prepare('INSERT INTO order_items (order_id,sku_id,quantity,unit_price,line_total,created_at,updated_at) VALUES (?,?,?,?,?,?,?)');
    $ids = [];
    foreach ($plan['missing'] as $row) {
        $insert->execute(array_map(fn ($field) => $row[$field], ['order_id', 'sku_id', 'quantity', 'unit_price', 'line_total', 'created_at', 'updated_at']));
        $ids[] = (int) $target->lastInsertId();
    }

    return $ids;
}

if (defined('PREORDER_RECOVERY_LIBRARY_ONLY')) {
    return;
}

try {
    $mode = '__MODE__';
    syncGuard(in_array($mode, ['Check', 'Apply'], true), 'Invalid recovery mode');
    $expectedHash = '__PLAN_HASH__';
    $ownsMaintenance = false;
    $root = '/home/szeganet/preorder-production-git';
    $stage = '/home/szeganet/preorder-staging-releases/20261029-561a247';
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    syncGuard(base_path() === $root && config('database.connections.mysql.database') === 'szeganet_elorendeles', 'Production recovery isolation failed');
    $target = DB::connection()->getPdo();
    syncGuard($target->query('SELECT DATABASE()')->fetchColumn() === 'szeganet_elorendeles', 'Wrong target database');
    $env = Dotenv::parse(file_get_contents($stage.'/.env'));
    syncGuard($env['DB_DATABASE'] === 'szeganet_preorder_test' && empty($env['DB_URL']), 'Wrong recovery source');
    $source = new PDO('mysql:host='.$env['DB_HOST'].';port='.($env['DB_PORT'] ?? '3306').';dbname=szeganet_preorder_test;charset=utf8mb4', $env['DB_USERNAME'], $env['DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $source->exec('SET TRANSACTION READ ONLY');
    $source->beginTransaction();
    if ($mode === 'Check') {
        $target->exec('SET TRANSACTION READ ONLY');
        $target->beginTransaction();
    }
    $plan = recoveryPlan($source, $target);
    if ($mode === 'Apply') {
        syncGuard($plan['can_apply'] && hash_equals($plan['hash'], $expectedHash), 'Recovery plan changed or contains conflicts');
        syncGuard($plan['missing'] !== [] && ! $app->isDownForMaintenance(), 'No missing rows or production is already in maintenance');
        $audit = '/home/szeganet/.preorder-production-releases/recover-A19001W27-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(6));
        syncGuard(mkdir($audit, 0700), 'Cannot create private recovery audit');
        syncWrite($audit.'/plan.json', json_encode($plan, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        syncRun([PHP_BINARY, 'artisan', 'down', '--retry=30', '--no-interaction'], 'maintenance-down', $root, $audit);
        $ownsMaintenance = true;
        syncBackup(config('database.connections.mysql'), $root, $audit);
        $target->beginTransaction();
        recoveryRows($target, 'SELECT id FROM products WHERE id=? FOR UPDATE', [$plan['target_product']['id']]);
        recoveryRows($target, 'SELECT id FROM skus WHERE product_id=? ORDER BY id FOR UPDATE', [$plan['target_product']['id']]);
        $orderIds = array_values(array_unique(array_map('intval', array_column($plan['missing'], 'order_id'))));
        sort($orderIds);
        recoveryRows($target, 'SELECT id FROM orders WHERE id IN ('.implode(',', $orderIds).') ORDER BY id FOR UPDATE');
        $lockedPlan = recoveryPlan($source, $target);
        syncGuard(hash_equals($expectedHash, $lockedPlan['hash']) && $lockedPlan['can_apply'], 'Recovery source or target changed before locking');
        $oldIds = $target->query('SELECT id FROM order_items ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $volatile = ['cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens', 'imports', 'exports', 'failed_import_rows'];
        $before = [];
        foreach ($target->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (! in_array($table, $volatile, true)) {
                $before[$table] = syncFingerprint($target, $table);
            }
        }
        syncWrite($audit.'/before.json', json_encode($before, JSON_THROW_ON_ERROR));
        $inserted = recoveryInsert($target, $lockedPlan);
        $after = recoveryPlan($source, $target);
        syncGuard($after['can_apply'] && $after['missing'] === [] && count($inserted) === count($lockedPlan['missing']), 'Restored rows failed verification');
        foreach ($before as $table => $fingerprint) {
            $actual = ($table === 'order_items' && $oldIds === [])
                ? ['rows' => 0, 'sha256' => hash('sha256', ''), 'columns' => $fingerprint['columns']]
                : syncFingerprint($target, $table, $table === 'order_items' ? $oldIds : null, $fingerprint['columns']);
            syncGuard($actual === $fingerprint, 'Existing data changed during recovery: '.$table);
        }
        $target->commit();
        $receipt = ['status' => 'restored', 'model' => 'A19001W27', 'inserted_rows' => count($inserted),
            'quantity' => array_sum(array_column($lockedPlan['missing'], 'quantity')), 'colors' => $after['colors'],
            'affected_orders' => count($orderIds), 'inserted_ids' => $inserted, 'unchanged_existing_tables' => count($before),
            'backup' => $audit.'/database-before.sql.gz'];
        syncWrite($audit.'/result.json', json_encode($receipt, JSON_THROW_ON_ERROR));
        $source->rollBack();
        syncRun([PHP_BINARY, 'artisan', 'up', '--no-interaction'], 'maintenance-up', $root, $audit);
        $ownsMaintenance = false;
        echo json_encode($receipt, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;

        return;
    }
    $source->rollBack();
    $target->rollBack();
    echo json_encode(['status' => 'checked', 'plan_hash' => $plan['hash'], 'can_apply' => $plan['can_apply'],
        'source_product' => $plan['source_product'], 'target_product' => $plan['target_product'],
        'colors' => $plan['colors'], 'source_skus' => $plan['source_skus'], 'target_skus' => $plan['target_skus'],
        'missing_rows' => count($plan['missing']), 'missing_quantity' => array_sum(array_column($plan['missing'], 'quantity')),
        'affected_orders' => count(array_unique(array_column($plan['missing'], 'order_id'))),
        'already_identical_rows' => count($plan['identical']), 'conflicts' => $plan['conflicts']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
} catch (Throwable $error) {
    if (isset($target) && $target->inTransaction()) {
        $target->rollBack();
    }
    if (isset($source) && $source->inTransaction()) {
        $source->rollBack();
    }
    if ($ownsMaintenance ?? false) {
        try {
            syncRun([PHP_BINARY, 'artisan', 'up', '--no-interaction'], 'maintenance-up-after-stop', $root, $audit);
        } catch (Throwable) {
        }
    }
    fwrite(STDERR, 'Recovery stopped: '.($error instanceof DomainException ? $error->getMessage() : get_class($error)).PHP_EOL);
    exit(1);
}
