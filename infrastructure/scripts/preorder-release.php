<?php

declare(strict_types=1);
use Dotenv\Dotenv;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

function syncGuard(bool $ok, string $message): void
{
    if (! $ok) {
        throw new DomainException($message);
    }
}
function syncWrite(string $path, string $data): void
{
    $previousMask = umask(0077);
    try {
        $file = fopen($path, 'xb');
    } finally {
        umask($previousMask);
    }
    syncGuard($file !== false, 'Audit file already exists');
    try {
        syncGuard(fwrite($file, $data) === strlen($data), 'Incomplete audit write');
    } finally {
        fclose($file);
    } chmod($path, 0600);
}
function syncRead(array $command, string $root): string
{
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    syncGuard(is_resource($process), 'Cannot start read-only command');
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    syncGuard(proc_close($process) === 0, 'Read-only command failed');

    return trim($out);
}
function syncRun(array $command, string $name, string $root, string $audit): string
{
    $out = $audit.'/'.$name.'.stdout';
    $err = $audit.'/'.$name.'.stderr';
    syncGuard(! file_exists($out) && ! file_exists($err), 'Operation log already exists');
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $out, 'x'], 2 => ['file', $err, 'x']], $pipes, $root);
    syncGuard(is_resource($process), 'Cannot start operation');
    $exit = proc_close($process);
    chmod($out, 0600);
    chmod($err, 0600);
    syncGuard($exit === 0, 'Operation failed: '.$name.'; inspect private audit logs');

    return trim(file_get_contents($out));
}
function syncFingerprint(PDO $db, string $table, ?array $ids = null, ?array $columns = null): array
{
    $quote = static fn ($v) => '`'.str_replace('`', '``', $v).'`';
    $keys = $db->query('SHOW KEYS FROM '.$quote($table).' WHERE Key_name=\'PRIMARY\'')->fetchAll(PDO::FETCH_ASSOC);
    usort($keys, static fn ($a, $b) => $a['Seq_in_index'] <=> $b['Seq_in_index']);
    $available = $db->query('SHOW COLUMNS FROM '.$quote($table))->fetchAll(PDO::FETCH_COLUMN);
    $columns ??= $available;
    syncGuard(array_diff($columns, $available) === [], 'An existing database column was removed');
    $order = array_column($keys, 'Column_name') ?: $columns;
    $sql = 'SELECT '.implode(',', array_map($quote, $columns)).' FROM '.$quote($table).($ids === null ? '' : ' WHERE id IN ('.implode(',', array_map('intval', $ids)).')')
        .' ORDER BY '.implode(',', array_map($quote, $order));
    $statement = $db->query($sql);
    $hash = hash_init('sha256');
    $count = 0;
    while ($row = $statement->fetch(PDO::FETCH_NUM)) {
        hash_update($hash, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
        $count++;
    }
    $statement->closeCursor();

    return ['rows' => $count, 'sha256' => hash_final($hash), 'columns' => $columns];
}
function syncBackup(array $cfg, string $root, string $audit, array $invalidViews = []): void
{
    $quote = static fn ($v) => '"'.strtr((string) $v, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']).'"';
    $client = $audit.'/temporary-backup-client.cnf';
    $text = "[client]\n";
    foreach (['host' => $cfg['host'], 'port' => $cfg['port'], 'user' => $cfg['username'], 'password' => $cfg['password']] as $key => $value) {
        $text .= $key.'='.$quote($value)."\n";
    }
    syncWrite($client, $text);
    try {
        $path = $audit.'/database-before.sql.gz';
        syncGuard(! file_exists($path), 'Backup already exists');
        $gzip = gzopen($path, 'wb6');
        syncGuard($gzip !== false, 'Cannot create compressed backup');
        $arguments = ['/usr/bin/mariadb-dump', '--defaults-extra-file='.$client, '--single-transaction', '--quick', '--skip-lock-tables',
            '--no-tablespaces', '--hex-blob', '--routines', '--triggers', '--events', '--default-character-set=utf8mb4'];
        foreach ($invalidViews as $name => $definition) {
            $arguments[] = '--ignore-table='.$cfg['database'].'.'.$name;
        }
        $arguments[] = $cfg['database'];
        $process = proc_open($arguments,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $audit.'/database-dump.stderr', 'x']], $pipes, $root);
        syncGuard(is_resource($process), 'Cannot start database backup');
        $hash = hash_init('sha256');
        $size = 0;
        while (! feof($pipes[1])) {
            $chunk = fread($pipes[1], 1024 * 1024);
            syncGuard($chunk !== false, 'Cannot read backup stream');
            if ($chunk === '') {
                continue;
            } hash_update($hash, $chunk);
            $size += strlen($chunk);
            syncGuard(gzwrite($gzip, $chunk) === strlen($chunk), 'Incomplete compressed backup');
        }
        fclose($pipes[1]);
        $status = proc_close($process);
        foreach ($invalidViews as $name => $definition) {
            $chunk = "\n-- Definition of a pre-existing invalid view; no underlying data is stored in views.\n"
                .'DROP VIEW IF EXISTS `'.str_replace('`', '``', $name)."`;\n".$definition['Create View'].";\n";
            hash_update($hash, $chunk);
            $size += strlen($chunk);
            syncGuard(gzwrite($gzip, $chunk) === strlen($chunk), 'Incomplete view-definition backup');
        }
        gzclose($gzip);
        chmod($path, 0600);
        chmod($audit.'/database-dump.stderr', 0600);
        syncGuard($status === 0 && $size > 100, 'Database backup failed; inspect private log');
        $expected = hash_final($hash);
        $file = gzopen($path, 'rb');
        $actual = hash_init('sha256');
        while (! gzeof($file)) {
            $chunk = gzread($file, 1024 * 1024);
            syncGuard($chunk !== false, 'Cannot verify compressed backup');
            hash_update($actual, $chunk);
        }
        gzclose($file);
        syncGuard(hash_final($actual) === $expected, 'Backup verification failed');
        syncWrite($audit.'/backup.json', json_encode(['file' => $path, 'compressed_bytes' => filesize($path), 'sql_bytes' => $size, 'sql_sha256' => $expected,
            'pre_existing_invalid_views_definition_only' => array_keys($invalidViews)], JSON_THROW_ON_ERROR));
    } finally {
        if (is_file($client)) {
            unlink($client);
        }
    }
}

function preorderReleaseTarget(string $target): array
{
    return match ($target) {
        'Nas' => ['root' => '/var/www/html', 'database' => 'preorder_dev', 'branch' => 'feature/pricing-module'],
        'Staging' => ['root' => '/home/szeganet/preorder-staging-releases/20261029-561a247', 'database' => 'szeganet_preorder_test', 'branch' => 'release/pricing-staging-20261029'],
        default => throw new DomainException('Only NAS and staging are supported; production is never a deployment target'),
    };
}

function preorderAuditMigrationPath(): string
{
    return 'database/migrations/2026_11_26_090000_create_order_status_logs_table.php';
}

function preorderAuditMigrationValidate(string $contents): void
{
    syncGuard(hash('sha256', str_replace("\r\n", "\n", $contents)) === 'b315e15326a85730fdd853efa9adb6c58c0fee1cbfdc89cc12e6e783d7b2c168', 'Reviewed audit migration content changed');
}

function preorderAuditAddedRows(string $table, array $rows, array $existingIds, int $batch): void
{
    syncGuard(in_array($table, ['permissions', 'migrations'], true), 'Unsupported audit migration table');
    $existingIds = array_map('strval', $existingIds);
    $added = array_values(array_filter($rows, static fn ($row) => ! in_array((string) $row['id'], $existingIds, true)));
    syncGuard(count($added) === 1, 'Unexpected added rows: '.$table);
    syncGuard($table === 'permissions'
        ? $added[0]['name'] === 'View:OrderStatusHistory' && $added[0]['guard_name'] === 'web'
        : $added[0]['migration'] === basename(preorderAuditMigrationPath(), '.php') && (int) $added[0]['batch'] === $batch, 'Unexpected migration/permission addition');
}

function preorderCatalogMigrationPath(): string
{
    return 'database/migrations/2026_11_30_100000_create_catalog_processing_tables.php';
}

function preorderCatalogMigrationValidate(string $contents): void
{
    syncGuard(hash('sha256', str_replace("\r\n", "\n", $contents)) === 'd6725284bb9413f8ba31bbc22d896a9c5f63ee590a6d1531f1c42b00525c528c', 'Reviewed catalogue migration content changed');
}

function preorderCatalogAddedRows(string $table, array $rows, array $existingIds, int $batch): void
{
    syncGuard(in_array($table, ['permissions', 'migrations'], true), 'Unsupported catalogue migration table');
    $existingIds = array_map('strval', $existingIds);
    $added = array_values(array_filter($rows, static fn ($row) => ! in_array((string) $row['id'], $existingIds, true)));
    if ($table === 'permissions') {
        $names = array_column($added, 'name');
        sort($names);
        syncGuard(count($added) === 2 && $names === ['Apply:Catalog', 'Process:Catalog']
            && array_unique(array_column($added, 'guard_name')) === ['web'], 'Unexpected catalogue permission additions');
    } else {
        syncGuard(count($added) === 1 && $added[0]['migration'] === basename(preorderCatalogMigrationPath(), '.php')
            && (int) $added[0]['batch'] === $batch, 'Unexpected catalogue migration addition');
    }
}

function preorderColumnPresetsMigrationPath(): string
{
    return 'database/migrations/2026_12_03_100000_create_admin_column_presets_table.php';
}

function preorderColumnPresetsMigrationValidate(string $contents): void
{
    syncGuard(hash('sha256', str_replace("\r\n", "\n", $contents)) === '30cb211d924224c1caaad543e60aba056280f2810588abd1d5c6a01a786fdbea', 'Reviewed column preset migration content changed');
}

function preorderColumnPresetsAddedRows(string $table, array $rows, array $existingIds, int $batch): void
{
    syncGuard(in_array($table, ['permissions', 'migrations'], true), 'Unsupported column preset migration table');
    $existingIds = array_map('strval', $existingIds);
    $added = array_values(array_filter($rows, static fn ($row) => ! in_array((string) $row['id'], $existingIds, true)));
    if ($table === 'permissions') {
        syncGuard($added === [], 'Column presets must not add permissions');
    } else {
        syncGuard(count($added) === 1 && $added[0]['migration'] === basename(preorderColumnPresetsMigrationPath(), '.php')
            && (int) $added[0]['batch'] === $batch, 'Unexpected column preset migration addition');
    }
}

function preorderErpApiMigrationPath(): string
{
    return 'database/migrations/2026_12_08_100000_create_erp_order_api_tables.php';
}

function preorderErpApiMigrationValidate(string $contents): void
{
    syncGuard(hash('sha256', str_replace("\r\n", "\n", $contents)) === '5aaf5f67972f4ad2424224a312b8722869efd3947d000c41bc6f30135b475646', 'Reviewed ERP order API migration content changed');
}

function preorderErpApiAddedRows(string $table, array $rows, array $existingIds, int $batch): void
{
    syncGuard(in_array($table, ['permissions', 'migrations'], true), 'Unsupported ERP API migration table');
    $existingIds = array_map('strval', $existingIds);
    $added = array_values(array_filter($rows, static fn ($row) => ! in_array((string) $row['id'], $existingIds, true)));
    if ($table === 'permissions') {
        $names = array_column($added, 'name');
        sort($names);
        syncGuard(count($added) === 2 && $names === ['Update:ErpOrderApiSettings', 'View:ErpOrderApiSettings']
            && array_unique(array_column($added, 'guard_name')) === [0 => 'web'], 'Unexpected ERP API permission additions');
    } else {
        syncGuard(count($added) === 1 && $added[0]['migration'] === basename(preorderErpApiMigrationPath(), '.php')
            && (int) $added[0]['batch'] === $batch, 'Unexpected ERP API migration addition');
    }
}

function preorderErpApiInitialSettingsValidate(array $rows): void
{
    syncGuard(count($rows) === 1, 'Expected one initial ERP API setting');
    $row = $rows[0];
    syncGuard((int) $row['id'] === 1 && (int) $row['is_enabled'] === 0 && (int) $row['revision'] === 1
        && $row['endpoint_url'] === null && $row['authorization_header'] === null && $row['updated_by'] === null, 'ERP API must start disabled without credentials');
}

function preorderCatalogGuardsMigrationPath(): string
{
    return 'database/migrations/2026_12_03_120000_protect_ordered_and_partner_visible_catalog_items.php';
}

function preorderCatalogGuardsMigrationValidate(string $contents): void
{
    syncGuard(hash('sha256', str_replace("\r\n", "\n", $contents)) === 'df4e8c409240e55d05ea4f2e79bbaf1a3a3d7a29bc7e67b3e1bf272f1cd4f87b', 'Reviewed catalog deletion migration content changed');
}

function preorderCatalogGuardsAddedRows(string $table, array $rows, array $existingIds, int $batch): void
{
    syncGuard(in_array($table, ['permissions', 'migrations'], true), 'Unsupported catalog guard migration table');
    $existingIds = array_map('strval', $existingIds);
    $added = array_values(array_filter($rows, static fn ($row) => ! in_array((string) $row['id'], $existingIds, true)));
    syncGuard($table === 'permissions' ? $added === [] : count($added) === 1
        && $added[0]['migration'] === basename(preorderCatalogGuardsMigrationPath(), '.php')
        && (int) $added[0]['batch'] === $batch, 'Unexpected catalog guard migration/permission addition');
}

function preorderCatalogGuardsVerify(PDO $db): void
{
    $rule = $db->query("SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE()
        AND TABLE_NAME='order_items' AND CONSTRAINT_NAME='order_items_sku_id_foreign' AND REFERENCED_TABLE_NAME='skus'")->fetchColumn();
    syncGuard($rule === 'RESTRICT', 'Order item SKU foreign key must restrict deletion');
    foreach (['products', 'colors', 'skus'] as $table) {
        $name = 'catalog_'.$table.'_delete_guard';
        $trigger = $db->query("SELECT EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION, ACTION_STATEMENT FROM information_schema.TRIGGERS
            WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='{$name}'")->fetch(PDO::FETCH_ASSOC);
        syncGuard($trigger && $trigger['EVENT_OBJECT_TABLE'] === $table && $trigger['ACTION_TIMING'] === 'BEFORE'
            && $trigger['EVENT_MANIPULATION'] === 'DELETE' && str_contains($trigger['ACTION_STATEMENT'], 'CATALOG_DELETE_BLOCKED')
            && str_contains($trigger['ACTION_STATEMENT'], 'visible_to_partners') && str_contains($trigger['ACTION_STATEMENT'], 'order_items')
            && str_contains($trigger['ACTION_STATEMENT'], 'item_assortments'), 'Catalog deletion trigger missing or incomplete: '.$table);
    }
}

function preorderCatalogGuardsPreflight(PDO $db): void
{
    $grants = $db->query('SHOW GRANTS FOR CURRENT_USER')->fetchAll(PDO::FETCH_COLUMN);
    $allowed = [];
    $database = (string) $db->query('SELECT DATABASE()')->fetchColumn();
    foreach ($grants as $grant) {
        if (preg_match('/^GRANT (.+) ON (.+) TO /i', $grant, $matches)) {
            $scope = str_replace(['`', '\\_', '\\%'], ['', '_', '%'], $matches[2]);
            if ($scope === '*.*' || $scope === $database.'.*') {
                $allowed = [...$allowed, ...explode(', ', strtoupper($matches[1]))];
            }
        }
    }
    syncGuard(in_array('ALL PRIVILEGES', $allowed, true) || array_diff(['ALTER', 'REFERENCES', 'TRIGGER'], $allowed) === [], 'Database account needs ALTER, REFERENCES and TRIGGER privileges');
    syncGuard((int) $db->query('SELECT COUNT(*) FROM order_items oi LEFT JOIN skus s ON s.id=oi.sku_id WHERE s.id IS NULL')->fetchColumn() === 0, 'Orphan order items require manual review before schema preparation');
}

function preorderCatalogGuardsProbe(PDO $db): void
{
    syncGuard(! $db->inTransaction(), 'Deletion probe requires its own rollback transaction');
    syncGuard((int) $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_TYPE='BASE TABLE' AND ENGINE<>'InnoDB'")->fetchColumn() === 0, 'Deletion probe requires transactional tables');
    foreach (['products', 'colors', 'skus'] as $table) {
        $visibleQuery = $table === 'products' ? 'SELECT id FROM products WHERE visible_to_partners=1 LIMIT 1'
            : "SELECT e.id FROM {$table} e JOIN products p ON p.id=e.product_id WHERE p.visible_to_partners=1 LIMIT 1";
        $orderId = match ($table) {
            'products' => 's.product_id', 'colors' => 's.color_id', 'skus' => 's.id',
        };
        $orderedQuery = "SELECT {$orderId} FROM skus s JOIN order_items oi ON oi.sku_id=s.id LIMIT 1";
        foreach ([$visibleQuery, $orderedQuery] as $query) {
            $id = $db->query($query)->fetchColumn();
            if ($id === false) {
                continue;
            }
            $blocked = false;
            $db->beginTransaction();
            try {
                $statement = $db->prepare("DELETE FROM {$table} WHERE id=?");
                $statement->execute([$id]);
            } catch (PDOException $error) {
                $blocked = ($error->errorInfo[0] ?? null) === '45000' && str_contains($error->getMessage(), 'CATALOG_DELETE_BLOCKED');
                syncGuard($blocked, 'Unexpected deletion probe failure');
            } finally {
                $db->rollBack();
            }
            syncGuard($blocked, 'Database deletion guard did not reject a protected record: '.$table);
        }
    }
}

function preorderReleaseCheckPaths(array $paths, bool $prepareOrderStatusAudit = false, bool $prepareCatalog = false, bool $prepareColumnPresets = false, bool $prepareCatalogGuards = false, bool $prepareErpApi = false): void
{
    syncGuard((int) $prepareOrderStatusAudit + (int) $prepareCatalog + (int) $prepareColumnPresets + (int) $prepareCatalogGuards + (int) $prepareErpApi <= 1, 'Only one schema preparation is supported');
    foreach ($paths as $path) {
        syncGuard(is_string($path) && $path !== '' && ! str_contains($path, "\n"), 'Invalid changed path');
        if ($prepareOrderStatusAudit && $path === preorderAuditMigrationPath()) {
            continue;
        }
        if ($prepareCatalog && $path === preorderCatalogMigrationPath()) {
            continue;
        }
        if ($prepareColumnPresets && $path === preorderColumnPresetsMigrationPath()) {
            continue;
        }
        if ($prepareCatalogGuards && $path === preorderCatalogGuardsMigrationPath()) {
            continue;
        }
        if ($prepareErpApi && $path === preorderErpApiMigrationPath()) {
            continue;
        }
        syncGuard(! preg_match('~^(?:\.env(?:$|\.)|public/(?:\.htaccess|error_log)$|composer\.(?:json|lock)$|package(?:-lock)?\.json$|yarn\.lock$|pnpm-lock\.|vite\.config\.|resources/(?:js|css)/|database/migrations/|infrastructure/(?:docker/|compose\.|docker-compose)|docker-compose|\.github/workflows/|\.gitmodules$|\.codex/|\.agents/)~', $path),
            'Requires separate schema/build/dependency/configuration preparation: '.$path);
    }
}

if (defined('PREORDER_DEPLOY_LIBRARY_ONLY')) {
    return;
}

$catalogLibrary = '__CATALOG_RUNTIME_LIBRARY__';
syncGuard(! str_starts_with($catalogLibrary, '__'), 'Catalogue runtime library missing');
eval(substr(base64_decode($catalogLibrary, true), 5));

$releaseOwnsMaintenance = false;
try {
    $target = '__TARGET__';
    $mode = '__MODE__';
    $expected = '__COMMIT__';
    $baseline = '__BASE_COMMIT__';
    $runId = '__RUN_ID__';
    $prepareOrderStatusAudit = '__PREPARE_ORDER_STATUS_AUDIT__' === '1';
    $prepareCatalog = '__PREPARE_CATALOG_PROCESSING__' === '1';
    $prepareColumnPresets = '__PREPARE_ADMIN_COLUMN_PRESETS__' === '1';
    $prepareCatalogGuards = '__PREPARE_CATALOG_DELETION_GUARDS__' === '1';
    $prepareErpApi = '__PREPARE_ERP_ORDER_API__' === '1';
    syncGuard((int) $prepareOrderStatusAudit + (int) $prepareCatalog + (int) $prepareColumnPresets + (int) $prepareCatalogGuards + (int) $prepareErpApi <= 1, 'Only one schema preparation is supported');
    $spec = preorderReleaseTarget($target);
    $nas = $target === 'Nas';
    $root = $spec['root'];
    $database = $spec['database'];
    syncGuard(in_array($mode, ['inspect', 'backup', 'deploy', 'verify', 'health', 'catalog-runtime'], true), 'Unsupported deployment mode');
    syncGuard((bool) preg_match('/^[a-f0-9]{40}$/D', $expected) && (bool) preg_match('/^[a-f0-9]{40}$/D', $baseline), 'Invalid commit');
    syncGuard((bool) preg_match('/^[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}$/D', $runId), 'Invalid deployment identifier');
    if (! $nas) {
        syncGuard(realpath($root) === $root && ! is_link($root), 'Unexpected staging path');
        require $root.'/vendor/autoload.php';
        $app = require $root.'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
    } else {
        $app = app();
    }
    syncGuard(base_path() === $root && config('database.default') === 'mysql', 'Unexpected application root or driver');
    $cfg = config('database.connections.mysql');
    syncGuard($cfg['database'] === $database && DB::selectOne('SELECT DATABASE() AS name')->name === $database, 'Wrong database');
    if (! $nas) {
        $env = Dotenv::parse(file_get_contents($root.'/.env'));
        syncGuard($app->environment('staging') && ($env['APP_ENV'] ?? '') === 'staging' && ($env['DB_DATABASE'] ?? '') === $database
            && ($env['DB_USERNAME'] ?? '') === 'szeganet_po_test' && empty($env['DB_URL']) && config('mail.default') === 'log'
            && parse_url(config('app.url'), PHP_URL_HOST) === 'teszt-rendeles.szeganet.hu', 'Staging isolation check failed');
    }
    $db = DB::connection()->getPdo();
    if (! $nas) {
        foreach ($db->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
            syncGuard((bool) preg_match('/^GRANT (.+?) ON (.+?) TO /', $grant, $matches), 'Unexpected grants');
            $scope = str_replace([chr(96), '\\'], '', $matches[2]);
            syncGuard(($matches[1] === 'USAGE' && $scope === '*.*') || $scope === $database.'.*', 'Staging privileges exceed its own database');
        }
    }
    $origin = syncRead(['git', 'remote', 'get-url', 'origin'], $root);
    syncGuard((bool) preg_match('~^(?:https://github\.com/|git@github\.com:|ssh://git@github\.com/)szentkatg/preorder(?:\.git)?/?$~', $origin), 'Unexpected repository');
    $installedBranch = syncRead(['git', 'branch', '--show-current'], $root);
    // Staging releases are intentionally pinned in detached HEAD; their source branch remains fixed.
    syncGuard($installedBranch === $spec['branch'] || (! $nas && $installedBranch === ''), 'Unexpected deployed branch: '.($installedBranch ?: '(detached HEAD)'));
    $head = syncRead(['git', 'rev-parse', 'HEAD'], $root);
    $dirty = array_values(array_filter(array_map('trim', explode("\n", syncRead(['git', 'status', '--porcelain', '--untracked-files=no'], $root)))));
    syncGuard($nas ? $dirty === [] : array_diff($dirty, ['M public/.htaccess', 'M public/error_log']) === [], 'Tracked remote modifications must be reviewed');
    $files = array_map(static fn ($path) => basename($path, '.php'), glob($root.'/database/migrations/*.php'));
    $applied = $db->query('SELECT migration FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
    if ($prepareCatalogGuards && ! in_array(basename(preorderCatalogGuardsMigrationPath(), '.php'), $applied, true)) {
        preorderCatalogGuardsPreflight($db);
    }
    $pending = array_values(array_diff($files, $applied));
    $php = $nas ? PHP_BINARY : '/opt/alt/php83/usr/bin/php';
    $auditRoot = $nas ? $root.'/storage/app/private/release-audit' : '/home/szeganet/preorder-staging-releases/.release-audit';
    $audit = $auditRoot.'/preorder-'.$runId.'-'.substr($expected, 0, 12);
    if ($mode === 'inspect') {
        $python = syncRead(['/bin/sh', '-c', 'command -v python3 || true'], $root);
        $pythonProbe = null;
        if ($python !== '') {
            try {
                $pythonProbe = json_decode(syncRead([$python, '-c', 'import sys,json,importlib.util; print(json.dumps({"version":sys.version.split()[0],"venv":importlib.util.find_spec("venv") is not None,"pip":importlib.util.find_spec("pip") is not None,"pdfium":importlib.util.find_spec("pypdfium2") is not None,"pillow":importlib.util.find_spec("PIL") is not None}))'], $root), true, flags: JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                $pythonProbe = ['available' => false];
            }
        }
        $catalogCapabilities = ['python' => $python, 'runtime' => $pythonProbe, 'proc_open' => function_exists('proc_open'),
            'flock' => syncRead(['/bin/sh', '-c', 'command -v flock || true'], $root),
            'crontab' => syncRead(['/bin/sh', '-c', 'command -v crontab || true'], $root),
            'euid' => function_exists('posix_geteuid') ? posix_geteuid() : null,
            'free_bytes' => disk_free_space($root), 'upload_max_filesize' => ini_get('upload_max_filesize'), 'post_max_size' => ini_get('post_max_size')];
        $catalogCapabilities['architecture'] = php_uname('m');
        $catalogCapabilities['alternate_python'] = array_values(array_filter(array_merge(
            glob('/opt/alt/python*/bin/python3*') ?: [], glob('/usr/local/bin/python3*') ?: []),
            static fn ($path) => is_executable($path) && (bool) preg_match('~/python3(?:\.\d+)?$~D', $path)));
        $catalogCapabilities['venv_ensurepip'] = $python !== '' && syncRead([$python, '-c', 'import importlib.util; print(importlib.util.find_spec("ensurepip") is not None)'], $root) === 'True';
        $resume = is_file($audit.'/before.json') ? json_decode(file_get_contents($audit.'/before.json'), true, flags: JSON_THROW_ON_ERROR) : null;
        echo json_encode(['status' => 'checked', 'environment' => $target, 'head' => $head, 'database' => $database,
            'catalog_active_runs' => in_array('catalog_processing_runs', $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true)
                ? (int) $db->query("SELECT COUNT(*) FROM catalog_processing_runs WHERE status IN ('queued','running','applying')")->fetchColumn() : 0,
            'maintenance' => $app->isDownForMaintenance(), 'pending_migrations' => $pending, 'dump_available' => is_executable('/usr/bin/mariadb-dump'),
            'resume_baseline' => $resume['head'] ?? null, 'verified' => is_file($audit.'/verified.json'), 'catalog_capabilities' => $catalogCapabilities], JSON_THROW_ON_ERROR).PHP_EOL;

        return;
    }
    if ($mode === 'catalog-runtime') {
        syncGuard($prepareCatalog && $head === $baseline && ! $app->isDownForMaintenance() && $pending === [], 'Runtime preparation prerequisites failed');
        $envHash = hash_file('sha256', $root.'/.env');
        $htaccessHash = hash_file('sha256', $root.'/public/.htaccess');
        $result = catalogRuntimePrepare($root, $nas);
        syncGuard(hash_file('sha256', $root.'/.env') === $envHash && hash_file('sha256', $root.'/public/.htaccess') === $htaccessHash, 'Environment or directory protection changed');
        echo json_encode(['status' => 'catalog_runtime_prepared', 'environment' => $target, 'runtime' => $result], JSON_THROW_ON_ERROR).PHP_EOL;

        return;
    }
    if ($mode === 'health') {
        syncGuard($head === $expected && ! $app->isDownForMaintenance() && $pending === [], 'Installed version, maintenance or migrations not ready');
        config(['session.driver' => 'array', 'cache.default' => 'array']);
        $checks = [];
        if ($prepareOrderStatusAudit) {
            $db->query('SELECT id, order_id, event, occurred_at, email_status FROM order_status_logs LIMIT 0')->closeCursor();
            syncGuard((int) $db->query("SELECT COUNT(*) FROM permissions WHERE name='View:OrderStatusHistory' AND guard_name='web'")->fetchColumn() === 1, 'Audit permission missing');
            $checks[] = ['audit_schema_and_permission' => true];
        }
        if ($prepareErpApi) {
            $db->query('SELECT id, order_id, status, http_status, erp_sordid FROM erp_order_api_attempts LIMIT 0')->closeCursor();
            $setting = $db->query('SELECT id, is_enabled FROM erp_order_api_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
            syncGuard($setting !== false, 'ERP API setting missing');
            syncGuard((int) $db->query("SELECT COUNT(*) FROM permissions WHERE name IN ('View:ErpOrderApiSettings','Update:ErpOrderApiSettings') AND guard_name='web'")->fetchColumn() === 2, 'ERP API permissions missing');
            $checks[] = ['erp_api_schema_and_permissions' => true, 'erp_api_enabled' => (bool) $setting['is_enabled']];
        }
        if ($prepareCatalog || is_file($root.'/config/catalog-processing.php')) {
            catalogRuntimeCheck($root);
            syncRead([$php, 'artisan', 'catalog:doctor', '--queue-probe', '--wait=80'], $root);
            $checks[] = ['catalog_runtime_and_non_root_worker' => true];
        }
        if ($nas) {
            $web = posix_getpwnam('www-data');
            syncGuard($web !== false, 'Missing web-worker account');
            foreach (glob(storage_path('framework/views/*.php')) as $file) {
                $s = stat($file);
                $readable = $s['uid'] === $web['uid'] ? ($s['mode'] & 0400) : ($s['gid'] === $web['gid'] ? ($s['mode'] & 0040) : ($s['mode'] & 0004));
                syncGuard((bool) $readable, 'A compiled view is not readable by the web worker');
            }
            foreach (['/admin/login', '/partner/login'] as $path) {
                $context = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 20, 'ignore_errors' => true, 'follow_location' => 0,
                    'header' => "Host: ds.szeganet.hu:8089\r\n"]]);
                $body = file_get_contents('http://preorder-v2-dev-nginx'.$path, false, $context);
                preg_match('/^HTTP\/\S+\s+(\d+)/', $http_response_header[0] ?? '', $match);
                syncGuard(($match[1] ?? '') === '200' && $body !== false && $body !== '', 'Nginx/FPM login HTTP check failed');
                $checks[] = ['path' => $path, 'status' => 200];
            }
        } else {
            $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
            foreach (['/admin/login', '/partner/login'] as $path) {
                $request = Request::create(rtrim(config('app.url'), '/').$path, 'GET');
                $response = $kernel->handle($request);
                syncGuard($response->getStatusCode() === 200 && strlen($response->getContent()) > 100, 'Staging application login rendering failed');
                $checks[] = ['path' => $path, 'status' => $response->getStatusCode()];
                $kernel->terminate($request, $response);
            }
            $context = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 20, 'ignore_errors' => true, 'follow_location' => 0]]);
            $body = file_get_contents('https://teszt-rendeles.szeganet.hu/admin/login', false, $context);
            preg_match('/^HTTP\/\S+\s+(\d+)/', $http_response_header[0] ?? '', $match);
            syncGuard(($match[1] ?? '') === '401', 'Staging directory protection HTTP check failed');
            $checks[] = ['path' => 'public HTTPS /admin/login', 'status' => 401];
        }
        echo json_encode(['status' => 'healthy', 'environment' => $target, 'head' => $head, 'checks' => $checks], JSON_THROW_ON_ERROR).PHP_EOL;

        return;
    }
    $lock = fopen(sys_get_temp_dir().'/preorder-'.strtolower($target).'-release.lock', 'c');
    syncGuard($lock !== false && flock($lock, LOCK_EX | LOCK_NB), 'Another release operation is in progress');
    // Compiled views must remain readable by FPM, including when the NAS runner is root.
    umask(0022);
    $php = $nas ? PHP_BINARY : '/opt/alt/php83/usr/bin/php';
    syncGuard($pending === [], 'Pending migrations require separate preparation');
    if ($mode === 'backup') {
        syncGuard($head === $baseline && ! $app->isDownForMaintenance(), 'Server changed or already in maintenance');
        syncGuard(! file_exists($audit) && is_executable('/usr/bin/mariadb-dump'), 'Audit already exists or dump executable missing');
        if (in_array('catalog_processing_runs', $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true)) {
            syncGuard((int) $db->query("SELECT COUNT(*) FROM catalog_processing_runs WHERE status IN ('queued','running','applying')")->fetchColumn() === 0,
                'Wait for active catalogue jobs to finish before deploying');
        }
        syncRead(['git', 'fetch', '--no-tags', 'origin', 'refs/heads/'.$spec['branch']], $root);
        syncGuard(syncRead(['git', 'rev-parse', 'FETCH_HEAD'], $root) === $expected, 'Published target changed');
        $changes = array_values(array_filter(explode("\n", syncRead(['git', 'diff', '--name-only', $baseline, $expected], $root))));
        preorderReleaseCheckPaths($changes, $prepareOrderStatusAudit, $prepareCatalog, $prepareColumnPresets, $prepareCatalogGuards, $prepareErpApi);
        $prepareAudit = $prepareOrderStatusAudit && in_array(preorderAuditMigrationPath(), $changes, true);
        $migrationPreparation = null;
        if ($prepareAudit) {
            preorderAuditMigrationValidate(syncRead(['git', 'show', $expected.':'.preorderAuditMigrationPath()], $root)."\n");
            syncGuard(! in_array('order_status_logs', $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true), 'Audit table already exists; review baseline');
            syncGuard((int) $db->query("SELECT COUNT(*) FROM permissions WHERE name='View:OrderStatusHistory' AND guard_name='web'")->fetchColumn() === 0, 'Audit permission already exists; review baseline');
            $migrationPreparation = [
                'permissions' => $db->query('SELECT id FROM permissions ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
                'migrations' => $db->query('SELECT id FROM migrations ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
                'batch' => (int) $db->query('SELECT MAX(batch) FROM migrations')->fetchColumn() + 1,
            ];
        }
        if ($prepareCatalog && in_array(preorderCatalogMigrationPath(), $changes, true)) {
            syncGuard(! $prepareAudit, 'Only one schema preparation is supported');
            catalogRuntimeCheck($root);
            preorderCatalogMigrationValidate(syncRead(['git', 'show', $expected.':'.preorderCatalogMigrationPath()], $root)."\n");
            foreach (['catalog_processing_batches', 'catalog_processing_runs', 'catalog_processing_items'] as $table) {
                syncGuard(! in_array($table, $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true), 'Catalogue table already exists');
            }
            syncGuard((int) $db->query("SELECT COUNT(*) FROM permissions WHERE name IN ('Process:Catalog','Apply:Catalog') AND guard_name='web'")->fetchColumn() === 0, 'Catalogue permissions already exist');
            $migrationPreparation = ['kind' => 'catalog',
                'permissions' => $db->query('SELECT id FROM permissions ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
                'migrations' => $db->query('SELECT id FROM migrations ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
                'batch' => (int) $db->query('SELECT MAX(batch) FROM migrations')->fetchColumn() + 1];
        }
        if ($prepareColumnPresets && in_array(preorderColumnPresetsMigrationPath(), $changes, true)) {
            syncGuard($migrationPreparation === null, 'Only one schema preparation is supported');
            preorderColumnPresetsMigrationValidate(syncRead(['git', 'show', $expected.':'.preorderColumnPresetsMigrationPath()], $root)."\n");
            syncGuard(! in_array('admin_column_presets', $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true), 'Column preset table already exists; review baseline');
            syncGuard(! in_array(basename(preorderColumnPresetsMigrationPath(), '.php'), $applied, true), 'Column preset migration already recorded; review baseline');
            $migrationPreparation = ['kind' => 'column-presets'];
        }
        if ($prepareCatalogGuards && in_array(preorderCatalogGuardsMigrationPath(), $changes, true)) {
            syncGuard($migrationPreparation === null, 'Only one schema preparation is supported');
            preorderCatalogGuardsMigrationValidate(syncRead(['git', 'show', $expected.':'.preorderCatalogGuardsMigrationPath()], $root)."\n");
            syncGuard(! in_array(basename(preorderCatalogGuardsMigrationPath(), '.php'), $applied, true), 'Catalog guard migration already recorded; review baseline');
            $migrationPreparation = ['kind' => 'catalog-guards'];
        }
        if ($prepareErpApi && in_array(preorderErpApiMigrationPath(), $changes, true)) {
            syncGuard($migrationPreparation === null, 'Only one schema preparation is supported');
            preorderErpApiMigrationValidate(syncRead(['git', 'show', $expected.':'.preorderErpApiMigrationPath()], $root)."\n");
            foreach (['erp_order_api_settings', 'erp_order_api_attempts'] as $table) {
                syncGuard(! in_array($table, $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true), 'ERP API table already exists; review baseline');
            }
            syncGuard(! in_array(basename(preorderErpApiMigrationPath(), '.php'), $applied, true), 'ERP API migration already recorded; review baseline');
            syncGuard((int) $db->query("SELECT COUNT(*) FROM permissions WHERE name IN ('View:ErpOrderApiSettings','Update:ErpOrderApiSettings') AND guard_name='web'")->fetchColumn() === 0, 'ERP API permissions already exist; review baseline');
            $migrationPreparation = ['kind' => 'erp-order-api'];
        }
        if (! is_dir($auditRoot)) {
            syncGuard(mkdir($auditRoot, 0700, true), 'Cannot create private audit root');
        }
        syncGuard(! is_link($auditRoot) && mkdir($audit, 0700), 'Cannot create private release audit');
        syncRun([$php, 'artisan', 'down', '--retry=30', '--no-interaction'], 'maintenance-down', $root, $audit);
        $releaseOwnsMaintenance = true;
        if ($migrationPreparation !== null) {
            foreach (['permissions', 'migrations'] as $table) {
                $migrationPreparation[$table] = $db->query('SELECT id FROM `'.$table.'` ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
            }
            $migrationPreparation['batch'] = (int) $db->query('SELECT MAX(batch) FROM migrations')->fetchColumn() + 1;
        }
        $volatile = ['cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens', 'imports', 'exports', 'failed_import_rows'];
        $fingerprints = [];
        foreach ($db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (! in_array($table, $volatile, true)) {
                $fingerprints[$table] = syncFingerprint($db, $table);
            }
        }
        $views = [];
        $invalidViews = [];
        foreach ($db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='VIEW'")->fetchAll(PDO::FETCH_COLUMN) as $view) {
            $quoted = chr(96).str_replace(chr(96), chr(96).chr(96), $view).chr(96);
            $views[$view] = $db->query('SHOW CREATE VIEW '.$quoted)->fetch(PDO::FETCH_ASSOC);
            try {
                $db->query('SELECT * FROM '.$quoted.' LIMIT 0')->closeCursor();
            } catch (PDOException $error) {
                syncGuard((int) ($error->errorInfo[1] ?? 0) === 1356, 'Unexpected existing view error');
                $invalidViews[$view] = $views[$view];
            }
        }
        $before = ['head' => $head, 'target' => $expected, 'fingerprints' => $fingerprints, 'view_definitions' => $views,
            'migration_preparation' => $migrationPreparation,
            'tables' => $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN),
            'env_sha256' => hash_file('sha256', $root.'/.env'), 'htaccess_sha256' => hash_file('sha256', $root.'/public/.htaccess'),
            'production_head' => $nas ? null : syncRead(['git', 'rev-parse', 'HEAD'], '/home/szeganet/preorder-production-git')];
        syncWrite($audit.'/before.json', json_encode($before, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        syncWrite($audit.'/public-htaccess.before', file_get_contents($root.'/public/.htaccess'));
        syncBackup($cfg, $root, $audit, $invalidViews);
        echo json_encode(['status' => 'backup_ready', 'environment' => $target, 'run_id' => $runId, 'audit' => $audit], JSON_THROW_ON_ERROR).PHP_EOL;

        return;
    }
    syncGuard(is_file($audit.'/before.json') && is_file($audit.'/backup.json'), 'Verified backup is required');
    $before = json_decode(file_get_contents($audit.'/before.json'), true, flags: JSON_THROW_ON_ERROR);
    syncGuard($before['target'] === $expected && $before['head'] === $baseline, 'Backup does not match this release');
    $migrationPreparation = $before['migration_preparation'] ?? null;
    $catalogMigration = ($migrationPreparation['kind'] ?? null) === 'catalog';
    $columnPresetsMigration = ($migrationPreparation['kind'] ?? null) === 'column-presets';
    $catalogGuardsMigration = ($migrationPreparation['kind'] ?? null) === 'catalog-guards';
    $erpApiMigration = ($migrationPreparation['kind'] ?? null) === 'erp-order-api';
    $preparedMigrationPath = $erpApiMigration ? preorderErpApiMigrationPath() : ($catalogGuardsMigration ? preorderCatalogGuardsMigrationPath() : ($catalogMigration ? preorderCatalogMigrationPath() : ($columnPresetsMigration ? preorderColumnPresetsMigrationPath() : preorderAuditMigrationPath())));
    $validatePreparedMigration = $erpApiMigration ? 'preorderErpApiMigrationValidate' : ($catalogGuardsMigration ? 'preorderCatalogGuardsMigrationValidate' : ($catalogMigration ? 'preorderCatalogMigrationValidate' : ($columnPresetsMigration ? 'preorderColumnPresetsMigrationValidate' : 'preorderAuditMigrationValidate')));
    $validatePreparedRows = $erpApiMigration ? 'preorderErpApiAddedRows' : ($catalogGuardsMigration ? 'preorderCatalogGuardsAddedRows' : ($catalogMigration ? 'preorderCatalogAddedRows' : ($columnPresetsMigration ? 'preorderColumnPresetsAddedRows' : 'preorderAuditAddedRows')));
    syncGuard($migrationPreparation === null || ($erpApiMigration ? $prepareErpApi : ($catalogGuardsMigration ? $prepareCatalogGuards : ($catalogMigration ? $prepareCatalog : ($columnPresetsMigration ? $prepareColumnPresets : $prepareOrderStatusAudit)))), 'This release requires its explicit schema preparation option');
    if ($mode === 'deploy') {
        syncGuard($head === $baseline && $app->isDownForMaintenance(), 'Server changed after backup');
        syncGuard(syncRead(['git', 'rev-parse', 'FETCH_HEAD'], $root) === $expected, 'Fetched target changed');
        preorderReleaseCheckPaths(array_values(array_filter(explode("\n", syncRead(['git', 'diff', '--name-only', $baseline, $expected], $root)))), $prepareOrderStatusAudit, $prepareCatalog, $prepareColumnPresets, $prepareCatalogGuards, $prepareErpApi);
        if ($migrationPreparation !== null) {
            $validatePreparedMigration(syncRead(['git', 'show', $expected.':'.$preparedMigrationPath], $root)."\n");
        }
        syncRun(['git', 'merge', '--ff-only', $expected], 'fast-forward', $root, $audit);
        syncRun([$php, 'artisan', 'optimize:clear', '--no-interaction'], 'optimize-clear', $root, $audit);
        if ($migrationPreparation !== null) {
            $migrationPath = $preparedMigrationPath;
            $validatePreparedMigration(file_get_contents($root.'/'.$migrationPath));
            syncRun([$php, 'artisan', 'migrate', '--path='.$migrationPath, '--force', '--no-interaction'], 'reviewed-migration', $root, $audit);
        }
        if (array_key_exists('filament:optimize-clear', Artisan::all())) {
            syncRun([$php, 'artisan', 'filament:optimize-clear', '--no-interaction'], 'filament-clear', $root, $audit);
        }
        syncRun([$php, 'artisan', 'optimize', '--no-interaction'], 'optimize', $root, $audit);
        if (is_file($root.'/config/catalog-processing.php')) {
            // Supervised workers exit gracefully after the maintenance window,
            // then restart with the new PHP classes. Never kill an active job.
            syncRun([$php, 'artisan', 'queue:restart', '--no-interaction'], 'queue-restart', $root, $audit);
        }
        syncWrite($audit.'/installed.json', json_encode(['commit' => $expected], JSON_THROW_ON_ERROR));
        echo json_encode(['status' => 'installed', 'environment' => $target, 'head' => $expected], JSON_THROW_ON_ERROR).PHP_EOL;

        return;
    }
    syncGuard($head === $expected && is_file($audit.'/installed.json'), 'Installation must complete before verification');
    syncGuard(hash_file('sha256', $root.'/.env') === $before['env_sha256'] && hash_file('sha256', $root.'/public/.htaccess') === $before['htaccess_sha256'], 'Environment or directory protection changed');
    if (! $nas) {
        syncGuard(syncRead(['git', 'rev-parse', 'HEAD'], '/home/szeganet/preorder-production-git') === $before['production_head'], 'Production code changed during staging release');
    }
    foreach ($before['fingerprints'] as $table => $fingerprint) {
        $ids = $migrationPreparation[$table] ?? null;
        // Empty old tables still need an empty-set fingerprint (never WHERE id IN ()).
        $actual = $ids === [] ? ['rows' => 0, 'sha256' => hash('sha256', ''), 'columns' => $fingerprint['columns']]
            : syncFingerprint($db, $table, $ids, $fingerprint['columns']);
        syncGuard($actual === $fingerprint, 'Existing data changed: '.$table);
    }
    if ($migrationPreparation !== null) {
        foreach (['permissions', 'migrations'] as $table) {
            $rows = $db->query('SELECT * FROM `'.$table.'` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
            $validatePreparedRows($table, $rows, $migrationPreparation[$table], $migrationPreparation['batch']);
        }
        $addedTables = $erpApiMigration ? ['erp_order_api_settings', 'erp_order_api_attempts'] : ($catalogGuardsMigration ? [] : ($catalogMigration ? ['catalog_processing_batches', 'catalog_processing_runs', 'catalog_processing_items'] : ($columnPresetsMigration ? ['admin_column_presets'] : ['order_status_logs'])));
        $expectedTables = [...$before['tables'], ...$addedTables];
        $actualTables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        sort($expectedTables);
        sort($actualTables);
        syncGuard($expectedTables === $actualTables, 'Unexpected schema');
        foreach ($addedTables as $table) {
            if ($erpApiMigration && $table === 'erp_order_api_settings') {
                preorderErpApiInitialSettingsValidate($db->query('SELECT id, is_enabled, endpoint_url, authorization_header, revision, updated_by FROM erp_order_api_settings')->fetchAll(PDO::FETCH_ASSOC));
            } else {
                syncGuard((int) $db->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn() === 0, 'Unexpected initial migration data');
            }
        }
    }
    if ($prepareCatalogGuards) {
        preorderCatalogGuardsVerify($db);
        preorderCatalogGuardsProbe($db);
    }
    foreach ($before['view_definitions'] as $view => $definition) {
        $quoted = chr(96).str_replace(chr(96), chr(96).chr(96), $view).chr(96);
        syncGuard($db->query('SHOW CREATE VIEW '.$quoted)->fetch(PDO::FETCH_ASSOC) === $definition, 'Existing view changed');
    }
    if (! is_file($audit.'/verified.json')) {
        syncWrite($audit.'/verified.json', json_encode(['commit' => $expected, 'unchanged_tables' => count($before['fingerprints'])], JSON_THROW_ON_ERROR));
    }
    if ($prepareCatalog) {
        catalogRuntimeCheck($root);
        $readyPath = catalogRuntimePaths($root)['base'].'/worker-ready';
        if (! is_file($readyPath)) {
            syncWrite($readyPath, $expected."\n");
            chmod($readyPath, 0644);
        }
    }
    syncRun([$php, 'artisan', 'up', '--no-interaction'], 'maintenance-up-'.bin2hex(random_bytes(3)), $root, $audit);
    echo json_encode(['status' => 'verified_live', 'environment' => $target, 'head' => $head,
        'business_tables_unchanged' => count($before['fingerprints']), 'backup' => $audit.'/database-before.sql.gz'], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    if ($releaseOwnsMaintenance && isset($root, $baseline)) {
        try {
            if (syncRead(['git', 'rev-parse', 'HEAD'], $root) === $baseline) {
                Artisan::call('up');
            }
        } catch (Throwable $ignored) {
        }
    }
    fwrite(STDERR, 'Release stopped: '.($error instanceof DomainException ? $error->getMessage() : get_class($error)).PHP_EOL);
    exit(1);
}
