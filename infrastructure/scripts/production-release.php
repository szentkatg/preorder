<?php

use App\Models\PartnerUser;
use App\Models\Product;
use App\Models\User;
use Dotenv\Dotenv;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

// Combined with the pure backup helpers by deploy-production.ps1, never routed through the NAS/staging target map.
function productionReleaseMigrations(bool $prepareOrderStatusAudit = false, bool $prepareCatalog = false, bool $prepareColumnPresets = false, bool $prepareCatalogGuards = false, bool $prepareErpApi = false, bool $prepareReferences = false, bool $prepareAddressGrants = false): array
{
    return [
        '2026_11_23_130000_add_partner_visibility_to_products_table',
        '2026_11_23_150000_add_exclusivity_to_products_table',
        '2026_11_23_160000_add_group_code_pattern_to_pricing_parameters',
        ...($prepareOrderStatusAudit ? [basename(preorderAuditMigrationPath(), '.php')] : []),
        ...($prepareCatalog ? [basename(preorderCatalogMigrationPath(), '.php')] : []),
        ...($prepareColumnPresets ? [basename(preorderColumnPresetsMigrationPath(), '.php')] : []),
        ...($prepareCatalogGuards ? [basename(preorderCatalogGuardsMigrationPath(), '.php')] : []),
        ...($prepareErpApi ? [basename(preorderErpApiMigrationPath(), '.php')] : []),
        ...($prepareReferences ? [basename(preorderReferencesMigrationPath(), '.php')] : []),
        ...($prepareAddressGrants ? [basename(preorderAddressGrantsMigrationPath(), '.php')] : []),
    ];
}

function productionReleasePaths(array $paths, bool $prepareOrderStatusAudit = false, bool $prepareCatalog = false, bool $prepareColumnPresets = false, bool $prepareCatalogGuards = false, bool $prepareErpApi = false, bool $prepareReferences = false, bool $prepareAddressGrants = false): void
{
    syncGuard(! $prepareOrderStatusAudit || (! $prepareCatalog && ! $prepareColumnPresets), 'Prepare audit migration separately');
    syncGuard(! $prepareCatalogGuards || (! $prepareOrderStatusAudit && ! $prepareCatalog && ! $prepareColumnPresets), 'Prepare catalog deletion guards separately');
    syncGuard(! $prepareErpApi || (! $prepareOrderStatusAudit && ! $prepareCatalog && ! $prepareColumnPresets && ! $prepareCatalogGuards), 'Prepare ERP order API separately');
    syncGuard(! ($prepareReferences || $prepareAddressGrants) || (! $prepareOrderStatusAudit && ! $prepareCatalog && ! $prepareColumnPresets && ! $prepareCatalogGuards && ! $prepareErpApi), 'Prepare references/address grants separately from other schema changes');
    $approved = array_map(fn ($name) => 'database/migrations/'.$name.'.php', productionReleaseMigrations($prepareOrderStatusAudit, $prepareCatalog, $prepareColumnPresets, $prepareCatalogGuards, $prepareErpApi, $prepareReferences, $prepareAddressGrants));
    preorderReleaseCheckPaths(array_values(array_diff($paths, $approved)));
}

function productionReleaseAdditiveRows(string $table, array $rows, array $ids, array $preparation): void
{
    syncGuard(in_array($table, ['permissions', 'migrations'], true), 'Unexpected production preparation table');
    $ids = array_map('strval', $ids);
    $added = array_values(array_filter($rows, fn ($row) => ! in_array((string) $row['id'], $ids, true)));
    if ($table === 'permissions') {
        if ($preparation['erp_api'] ?? false) {
            preorderErpApiAddedRows($table, $rows, $ids, $preparation['batch']);
        } elseif ($preparation['catalog']) {
            preorderCatalogAddedRows($table, $rows, $ids, $preparation['batch']);
        } else {
            syncGuard($added === [], 'Unexpected new production permission');
        }
    } else {
        $names = array_column($added, 'migration');
        $expected = $preparation['names'];
        sort($names);
        sort($expected);
        syncGuard($names === $expected, 'Unexpected new production migrations');
        foreach ($added as $row) {
            syncGuard((int) $row['batch'] === $preparation['batch'], 'Unexpected production migration batch');
        }
    }
}

if (defined('PREORDER_PRODUCTION_LIBRARY_ONLY')) {
    return;
}

$downStartedHere = false;
try {
    $mode = '__MODE__';
    $expected = '__COMMIT__';
    $runId = '__RUN_ID__';
    $prepareOrderStatusAudit = '__PREPARE_ORDER_STATUS_AUDIT__' === '1';
    $prepareCatalog = '__PREPARE_CATALOG_PROCESSING__' === '1';
    $prepareColumnPresets = '__PREPARE_ADMIN_COLUMN_PRESETS__' === '1';
    $prepareCatalogGuards = '__PREPARE_CATALOG_DELETION_GUARDS__' === '1';
    $prepareErpApi = '__PREPARE_ERP_ORDER_API__' === '1';
    $prepareReferences = '__PREPARE_ORDER_REFERENCE_NUMBERS__' === '1';
    $prepareAddressGrants = '__PREPARE_PARTNER_ADDRESS_GRANTS__' === '1';
    syncGuard(in_array($mode, ['inspect', 'backup', 'deploy', 'verify', 'smoke', 'health', 'catalog-runtime'], true), 'Invalid production phase');
    syncGuard((bool) preg_match('/^[a-f0-9]{40}$/D', $expected), 'Invalid production commit');
    syncGuard((bool) preg_match('/^[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}$/D', $runId), 'Invalid production run identifier');
    $root = '/home/szeganet/preorder-production-git';
    $stage = '/home/szeganet/preorder-staging-releases/20261029-561a247';
    $branch = 'release/production-20261122';
    $php = '/opt/alt/php83/usr/bin/php';
    syncGuard(realpath($root) === $root && ! is_link($root), 'Unexpected production root');
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $cfg = config('database.connections.mysql');
    $env = Dotenv::parse(file_get_contents($root.'/.env'));
    syncGuard(base_path() === $root && $app->environment('production') && ! config('app.debug')
        && config('database.default') === 'mysql' && $cfg['database'] === 'szeganet_elorendeles'
        && ($env['APP_ENV'] ?? '') === 'production' && ($env['DB_DATABASE'] ?? '') === 'szeganet_elorendeles'
        && empty($env['DB_URL']) && config('app.url') === 'https://rendeles.szeganet.hu', 'Production isolation guard failed');
    $db = DB::connection()->getPdo();
    syncGuard($db->query('SELECT DATABASE()')->fetchColumn() === 'szeganet_elorendeles', 'Wrong active database');
    syncGuard(syncRead(['git', 'branch', '--show-current'], $root) === $branch, 'Unexpected production branch');
    syncGuard((bool) preg_match('~^(?:https://github\.com/|git@github\.com:|ssh://git@github\.com/)szentkatg/preorder(?:\.git)?/?$~', syncRead(['git', 'remote', 'get-url', 'origin'], $root)), 'Unexpected production repository');
    syncGuard(syncRead(['git', 'rev-parse', 'HEAD'], $stage) === $expected, 'Target is not the installed staging commit');
    $head = syncRead(['git', 'rev-parse', 'HEAD'], $root);
    $dirty = array_filter(array_map('trim', explode("\n", syncRead(['git', 'status', '--porcelain', '--untracked-files=no'], $root))));
    syncGuard(array_diff($dirty, ['D public/error_log']) === [], 'Production has unreviewed tracked changes');
    // Inspect using the already deployed staging repository, without fetching into production.
    syncRead(['git', 'merge-base', '--is-ancestor', $head, $expected], $stage);
    $changes = array_filter(explode("\n", syncRead(['git', 'diff', '--name-only', $head, $expected], $stage)));
    productionReleasePaths($changes, $prepareOrderStatusAudit, $prepareCatalog, $prepareColumnPresets, $prepareCatalogGuards, $prepareErpApi, $prepareReferences, $prepareAddressGrants);
    $applied = $db->query('SELECT migration FROM migrations ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN);
    $targetFiles = array_map(fn ($file) => basename($file, '.php'), glob($stage.'/database/migrations/*.php'));
    $pending = array_values(array_diff($targetFiles, $applied));
    syncGuard(array_diff($pending, productionReleaseMigrations($prepareOrderStatusAudit, $prepareCatalog, $prepareColumnPresets, $prepareCatalogGuards, $prepareErpApi, $prepareReferences, $prepareAddressGrants)) === [], 'Unapproved pending production migration');
    $needsReferences = $prepareReferences && in_array(basename(preorderReferencesMigrationPath(), '.php'), $pending, true);
    $needsAddressGrants = $prepareAddressGrants && in_array(basename(preorderAddressGrantsMigrationPath(), '.php'), $pending, true);
    if ($prepareReferences) {
        preorderReferencesSourceValidate(file_get_contents($stage.'/'.preorderReferencesMigrationPath()), file_get_contents($stage.'/app/Services/Orders/OrderReferenceNumbers.php'));
    }
    if ($prepareAddressGrants) {
        preorderAddressGrantsMigrationValidate(file_get_contents($stage.'/'.preorderAddressGrantsMigrationPath()));
    }
    if ($needsReferences || $needsAddressGrants) {
        $allowedPending = [...($needsReferences ? [basename(preorderReferencesMigrationPath(), '.php')] : []),
            ...($needsAddressGrants ? [basename(preorderAddressGrantsMigrationPath(), '.php')] : [])];
        syncGuard(array_diff($pending, $allowedPending) === [], 'Only the reviewed reference/address-grant migrations may be pending');
    }
    // Frozen again under maintenance before the backup, never a write in Check.
    $referencePlan = $needsReferences ? preorderReferencesBaseline($db) : null;
    $needsErpApi = $prepareErpApi && in_array(basename(preorderErpApiMigrationPath(), '.php'), $pending, true);
    if ($prepareErpApi) {
        preorderErpApiMigrationValidate(file_get_contents($stage.'/'.preorderErpApiMigrationPath()));
    }
    if ($needsErpApi) {
        syncGuard($pending === [basename(preorderErpApiMigrationPath(), '.php')], 'ERP API must be the only pending production migration');
        syncGuard((int) $db->query("SELECT COUNT(*) FROM permissions WHERE name IN ('View:ErpOrderApiSettings','Update:ErpOrderApiSettings') AND guard_name='web'")->fetchColumn() === 0, 'ERP API permissions already exist without migration');
    }
    $needsCatalogMigration = $prepareCatalog && in_array(basename(preorderCatalogMigrationPath(), '.php'), $pending, true);
    $needsColumnPresets = $prepareColumnPresets && in_array(basename(preorderColumnPresetsMigrationPath(), '.php'), $pending, true);
    $needsCatalogGuards = $prepareCatalogGuards && in_array(basename(preorderCatalogGuardsMigrationPath(), '.php'), $pending, true);
    if ($needsCatalogGuards) {
        preorderCatalogGuardsPreflight($db);
    }
    if ($prepareCatalogGuards) {
        preorderCatalogGuardsMigrationValidate(file_get_contents($stage.'/'.preorderCatalogGuardsMigrationPath()));
    }
    if ($prepareCatalog) {
        preorderCatalogMigrationValidate(file_get_contents($stage.'/'.preorderCatalogMigrationPath()));
    }
    if ($prepareColumnPresets) {
        preorderColumnPresetsMigrationValidate(file_get_contents($stage.'/'.preorderColumnPresetsMigrationPath()));
    }
    $newTables = [...($needsCatalogMigration ? ['catalog_processing_batches', 'catalog_processing_runs', 'catalog_processing_items'] : []),
        ...($needsColumnPresets ? ['admin_column_presets'] : []),
        ...($needsErpApi ? ['erp_order_api_settings', 'erp_order_api_attempts'] : []),
        ...($needsReferences ? ['order_reference_counters', 'order_reference_changes'] : []),
        ...($needsAddressGrants ? ['partner_user_address_grants'] : [])];
    foreach ($newTables as $table) {
        syncGuard(! in_array($table, $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true), 'New production table already exists without migration');
    }
    if ($needsCatalogMigration) {
        syncGuard((int) $db->query("SELECT COUNT(*) FROM permissions WHERE name IN ('Process:Catalog','Apply:Catalog') AND guard_name='web'")->fetchColumn() === 0, 'Catalogue permissions already exist without migration');
    }
    $needsAuditMigration = $prepareOrderStatusAudit && in_array(basename(preorderAuditMigrationPath(), '.php'), $pending, true);
    if ($prepareOrderStatusAudit) {
        // Pin the actual tested target file, not merely a migration filename.
        preorderAuditMigrationValidate(file_get_contents($stage.'/'.preorderAuditMigrationPath()));
    }
    if ($needsAuditMigration) {
        syncGuard($pending === [basename(preorderAuditMigrationPath(), '.php')], 'Audit migration must be the only pending production migration');
        syncGuard(! in_array('order_status_logs', $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true), 'Audit table already exists without its migration');
        syncGuard((int) $db->query("SELECT COUNT(*) FROM permissions WHERE name='View:OrderStatusHistory' AND guard_name='web'")->fetchColumn() === 0, 'Audit permission already exists; inspect before migration');
    }
    $auditRoot = '/home/szeganet/.preorder-production-releases';
    $audit = $auditRoot.'/production-'.$runId.'-'.substr($expected, 0, 12);
    if ($mode === 'inspect') {
        syncGuard(is_executable('/usr/bin/mariadb-dump'), 'Backup executable missing');
        $directories = [];
        foreach (['public/catalogs', 'public/catalog-pages', 'public/product-images', 'storage/app/private/catalog-runtime'] as $directory) {
            $directories[$directory] = ['exists' => file_exists($root.'/'.$directory), 'symlink' => is_link($root.'/'.$directory), 'writable' => is_writable($root.'/'.$directory)];
        }
        echo json_encode(['status' => 'checked', 'head' => $head, 'target' => $expected, 'maintenance' => $app->isDownForMaintenance(),
            'migrations' => count($applied), 'approved_new_migrations' => $pending,
            'changed_files' => count($changes), 'audit' => $audit, 'php_version' => PHP_VERSION,
            'order_reference_changes_planned' => $referencePlan === null ? null : count($referencePlan['changes']),
            'catalog_directories' => $directories, 'python311' => is_executable('/opt/alt/python311/bin/python3.11'),
            'crontab' => is_executable('/usr/bin/crontab'), 'free_bytes' => disk_free_space($root),
            'quota' => syncRead(['/bin/sh', '-c', 'quota -s 2>/dev/null || true'], $root),
            'account_used_kb' => syncRead(['/bin/sh', '-c', 'du -sk /home/szeganet 2>/dev/null | cut -f1'], $root)], JSON_THROW_ON_ERROR).PHP_EOL;

        return;
    }
    if ($mode === 'catalog-runtime') {
        syncGuard($prepareCatalog && ! $app->isDownForMaintenance(), 'Production runtime preparation prerequisites failed');
        $envHash = hash_file('sha256', $root.'/.env');
        $accessHash = hash_file('sha256', $root.'/public/.htaccess');
        $runtime = productionCatalogPrepare($root, $stage);
        syncGuard($envHash === hash_file('sha256', $root.'/.env') && $accessHash === hash_file('sha256', $root.'/public/.htaccess'), 'Production environment or protection changed');
        echo json_encode(['status' => 'production_catalog_runtime_prepared', 'runtime' => $runtime], JSON_THROW_ON_ERROR).PHP_EOL;

        return;
    }
    if ($mode === 'health') {
        syncGuard($head === $expected && ! $app->isDownForMaintenance() && $pending === [], 'Production is not ready');
        $checks = [];
        if ($prepareReferences) {
            preorderReferencesSchemaVerify($db);
            $checks[] = ['order_reference_schema' => true];
        }
        if ($prepareAddressGrants) {
            $db->query('SELECT id, partner_user_id, partner_address_id FROM partner_user_address_grants LIMIT 0')->closeCursor();
            $checks[] = ['partner_address_grants_schema' => true];
        }
        if (is_file($root.'/config/catalog-processing.php')) {
            productionCatalogCheck($root);
            syncRead([$php, 'artisan', 'catalog:doctor', '--queue-probe', '--wait=80'], $root);
            $checks[] = ['catalog_runtime_and_non_root_worker' => true];
        }
        foreach (['/admin/login', '/partner/login'] as $path) {
            $context = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 20, 'ignore_errors' => true, 'follow_location' => 0]]);
            $body = file_get_contents('https://rendeles.szeganet.hu'.$path, false, $context);
            preg_match('/^HTTP\/\S+\s+(\d+)/', $http_response_header[0] ?? '', $match);
            syncGuard(($match[1] ?? '') === '200' && $body !== false && strlen($body) > 100, 'Public production login HTTP check failed: '.$path);
            $checks[] = ['path' => $path, 'status' => 200];
        }
        echo json_encode(['status' => 'healthy', 'head' => $head, 'checks' => $checks], JSON_THROW_ON_ERROR).PHP_EOL;

        return;
    }
    $lock = fopen('/tmp/preorder-production-release.lock', 'c');
    syncGuard($lock !== false && flock($lock, LOCK_EX | LOCK_NB), 'Another production phase is running');
    umask(0022);
    if ($mode === 'backup') {
        syncGuard(! $app->isDownForMaintenance() && ! file_exists($audit), 'Maintenance or audit already exists');
        if ($prepareCatalog) {
            productionCatalogCheck($root);
        }
        if (in_array('catalog_processing_runs', $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true)) {
            syncGuard((int) $db->query("SELECT COUNT(*) FROM catalog_processing_runs WHERE status IN ('queued','running','applying')")->fetchColumn() === 0, 'Wait for active production catalogue jobs');
        }
        syncRead(['git', 'fetch', '--no-tags', 'origin', 'refs/heads/'.$branch], $root);
        syncGuard(syncRead(['git', 'rev-parse', 'FETCH_HEAD'], $root) === $expected, 'Published target changed');
        if (! is_dir($auditRoot)) {
            syncGuard(mkdir($auditRoot, 0700), 'Cannot create audit root');
        }
        syncGuard(! is_link($auditRoot) && mkdir($audit, 0700), 'Cannot create private audit');
        syncRun(['git', 'archive', '--format=tar', '--output='.$audit.'/code-before.tar', 'HEAD'], 'archive-code', $root, $audit);
        chmod($audit.'/code-before.tar', 0600);
        syncWrite($audit.'/.env.before', file_get_contents($root.'/.env'));
        syncWrite($audit.'/public-htaccess.before', file_get_contents($root.'/public/.htaccess'));
        syncRun([$php, 'artisan', 'down', '--retry=30', '--no-interaction'], 'maintenance-down', $root, $audit);
        $downStartedHere = true;
        $referencePlan = $needsReferences ? preorderReferencesBaseline($db) : null;
        $fingerprints = [];
        $volatile = ['cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens', 'imports', 'exports', 'failed_import_rows', 'migrations'];
        foreach ($db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (! in_array($table, $volatile, true)) {
                $fingerprints[$table] = syncFingerprint($db, $table);
            }
        }
        $ordersBefore = $referencePlan !== null ? $fingerprints['orders'] : null;
        if ($referencePlan !== null) {
            $fingerprints['orders'] = syncFingerprint($db, 'orders', null, null, array_column($referencePlan['changes'], 'new_reference', 'order_id'));
        }
        $before = ['head' => $head, 'target' => $expected, 'fingerprints' => $fingerprints, 'migrations' => $applied,
            'orders_before' => $ordersBefore,
            'env_sha256' => hash_file('sha256', $root.'/.env'), 'htaccess_sha256' => hash_file('sha256', $root.'/public/.htaccess'),
            'public_mode' => fileperms($root.'/public') & 0777, 'stage_head' => $expected,
            'product_ids' => $db->query('SELECT id FROM products ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
            'tables' => $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN),
            'audit_preparation' => $needsAuditMigration ? [
                'permissions' => $db->query('SELECT id FROM permissions ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
                'migrations' => $db->query('SELECT id FROM migrations ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
                'migration_fingerprint' => syncFingerprint($db, 'migrations'),
                'batch' => (int) $db->query('SELECT MAX(batch) FROM migrations')->fetchColumn() + 1,
            ] : null,
            'additive_preparation' => ($needsCatalogMigration || $needsColumnPresets || $needsCatalogGuards || $needsErpApi || $needsReferences || $needsAddressGrants) ? [
                'catalog' => $needsCatalogMigration, 'column_presets' => $needsColumnPresets,
                'catalog_guards' => $needsCatalogGuards,
                'erp_api' => $needsErpApi,
                'references' => $needsReferences, 'address_grants' => $needsAddressGrants, 'reference_plan' => $referencePlan,
                'names' => [...($needsCatalogMigration ? [basename(preorderCatalogMigrationPath(), '.php')] : []), ...($needsColumnPresets ? [basename(preorderColumnPresetsMigrationPath(), '.php')] : []), ...($needsCatalogGuards ? [basename(preorderCatalogGuardsMigrationPath(), '.php')] : []), ...($needsErpApi ? [basename(preorderErpApiMigrationPath(), '.php')] : []), ...($needsReferences ? [basename(preorderReferencesMigrationPath(), '.php')] : []), ...($needsAddressGrants ? [basename(preorderAddressGrantsMigrationPath(), '.php')] : [])],
                'tables' => $newTables, 'permissions' => $db->query('SELECT id FROM permissions ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
                'migrations' => $db->query('SELECT id FROM migrations ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
                'migration_fingerprint' => syncFingerprint($db, 'migrations'),
                'batch' => (int) $db->query('SELECT MAX(batch) FROM migrations')->fetchColumn() + 1,
            ] : null];
        syncWrite($audit.'/before.json', json_encode($before, JSON_THROW_ON_ERROR));
        syncBackup($cfg, $root, $audit);
        echo json_encode(['status' => 'backup_ready', 'tables' => count($fingerprints), 'audit' => $audit], JSON_THROW_ON_ERROR).PHP_EOL;

        return;
    }
    syncGuard(is_file($audit.'/backup.json') && is_file($audit.'/before.json'), 'Verified production backup required');
    $before = json_decode(file_get_contents($audit.'/before.json'), true, flags: JSON_THROW_ON_ERROR);
    $auditPreparation = $before['audit_preparation'] ?? null;
    $additivePreparation = $before['additive_preparation'] ?? null;
    syncGuard($additivePreparation === null || ((! $additivePreparation['catalog'] || $prepareCatalog) && (! $additivePreparation['column_presets'] || $prepareColumnPresets)
        && (! ($additivePreparation['catalog_guards'] ?? false) || $prepareCatalogGuards)
        && (! ($additivePreparation['erp_api'] ?? false) || $prepareErpApi)
        && (! ($additivePreparation['references'] ?? false) || $prepareReferences)
        && (! ($additivePreparation['address_grants'] ?? false) || $prepareAddressGrants)), 'Resume requires the reviewed schema preparation options');
    syncGuard($auditPreparation === null || $prepareOrderStatusAudit, 'Resume requires the explicit audit migration option');
    syncGuard($before['target'] === $expected && ($head === $expected || $head === $before['head']), 'Backup and installed commit mismatch');
    syncGuard(hash_file('sha256', $root.'/.env') === $before['env_sha256'] && hash_file('sha256', $root.'/public/.htaccess') === $before['htaccess_sha256'], 'Runtime configuration changed');
    if ($mode === 'deploy') {
        syncGuard($app->isDownForMaintenance(), 'Production must remain in maintenance during installation');
        if ($head !== $expected) {
            syncRun(['git', 'merge', '--ff-only', $expected], 'fast-forward', $root, $audit);
        }
        $suffix = '-'.bin2hex(random_bytes(3));
        syncRun([$php, 'artisan', 'optimize:clear', '--no-interaction'], 'optimize-clear'.$suffix, $root, $audit);
        $files = array_map(fn ($f) => basename($f, '.php'), glob($root.'/database/migrations/*.php'));
        syncGuard(array_diff($files, $applied, productionReleaseMigrations($prepareOrderStatusAudit, $prepareCatalog, $prepareColumnPresets, $prepareCatalogGuards, $prepareErpApi, $prepareReferences, $prepareAddressGrants)) === [], 'Unapproved pending migration');
        if ($prepareReferences) {
            preorderReferencesSourceValidate(file_get_contents($root.'/'.preorderReferencesMigrationPath()), file_get_contents($root.'/app/Services/Orders/OrderReferenceNumbers.php'));
            if ($needsReferences) {
                syncGuard(app(\App\Services\Orders\OrderReferenceNumbers::class)->conversionPlan() == $additivePreparation['reference_plan'], 'Application reference plan differs from frozen production baseline');
            }
        }
        if ($prepareAddressGrants) {
            preorderAddressGrantsMigrationValidate(file_get_contents($root.'/'.preorderAddressGrantsMigrationPath()));
        }
        if ($prepareErpApi) {
            preorderErpApiMigrationValidate(file_get_contents($root.'/'.preorderErpApiMigrationPath()));
        }
        if ($prepareOrderStatusAudit) {
            preorderAuditMigrationValidate(file_get_contents($root.'/'.preorderAuditMigrationPath()));
        }
        if ($prepareCatalog) {
            preorderCatalogMigrationValidate(file_get_contents($root.'/'.preorderCatalogMigrationPath()));
        }
        if ($prepareColumnPresets) {
            preorderColumnPresetsMigrationValidate(file_get_contents($root.'/'.preorderColumnPresetsMigrationPath()));
        }
        if ($prepareCatalogGuards) {
            preorderCatalogGuardsMigrationValidate(file_get_contents($root.'/'.preorderCatalogGuardsMigrationPath()));
        }
        syncRun([$php, 'artisan', 'migrate', '--force', '--no-interaction'], 'migrate'.$suffix, $root, $audit);
        syncRun([$php, 'artisan', 'filament:optimize-clear', '--no-interaction'], 'filament-clear'.$suffix, $root, $audit);
        syncRun([$php, 'artisan', 'optimize', '--no-interaction'], 'optimize'.$suffix, $root, $audit);
        echo json_encode(['status' => 'installed', 'commit' => $expected, 'maintenance' => true], JSON_THROW_ON_ERROR).PHP_EOL;

        return;
    }
    syncGuard($head === $expected, 'Expected code must be installed');
    if ($mode === 'smoke') {
        // This process alone bypasses maintenance. Public access stays disabled until verification succeeds.
        PreventRequestsDuringMaintenance::except(['*']);
        config(['session.driver' => 'array', 'cache.default' => 'array', 'mail.default' => 'log']);
        // Some GET pages initialise personal table preferences. Roll those back
        // as well; no synthetic login or retained business-data write is needed.
        DB::beginTransaction();
        try {
            $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
            $checks = [];
            $get = function (string $path, ?object $user = null, string $guard = 'web', ?int $season = null) use ($kernel, &$checks): string {
                Auth::forgetGuards();
                if ($user) {
                    Auth::guard($guard)->setUser($user);
                }
                if ($season) {
                    session(['partner.season_id' => $season, 'partner.locale' => 'hu']);
                }
                $request = Request::create('https://rendeles.szeganet.hu'.$path, 'GET');
                $response = $kernel->handle($request);
                syncGuard($response->getStatusCode() === 200, 'HTTP render failed: '.$path.' ('.$response->getStatusCode().')');
                $body = (string) $response->getContent();
                $kernel->terminate($request, $response);
                $checks[] = ['path' => $path, 'status' => 200];

                return $body;
            };
            $get('/admin/login');
            $get('/partner/login');
            $admin = User::role('super_admin')->first();
            syncGuard($admin !== null, 'No super admin for smoke check');
            foreach (['/admin/products', '/admin/pricing-parameters', '/admin/pricing-product-overview', '/admin/pricing-huf-retail-calculations', '/admin/erp-partner-pool', '/admin/partner-users'] as $path) {
                $get($path, $admin);
            }
            if ($prepareErpApi) {
                $get('/admin/erp-order-api-settings', $admin);
                $db->query('SELECT id, order_id, status, http_status, erp_sordid FROM erp_order_api_attempts LIMIT 0')->closeCursor();
                syncGuard((int) $db->query("SELECT COUNT(*) FROM permissions WHERE name IN ('View:ErpOrderApiSettings','Update:ErpOrderApiSettings') AND guard_name='web'")->fetchColumn() === 2, 'ERP API permissions missing');
            }
            if ($prepareOrderStatusAudit) {
                $get('/admin/order-status-history', $admin);
                $db->query('SELECT id, order_id, event, occurred_at, email_status FROM order_status_logs LIMIT 0')->closeCursor();
                syncGuard((int) $db->query("SELECT COUNT(*) FROM permissions WHERE name='View:OrderStatusHistory' AND guard_name='web'")->fetchColumn() === 1, 'Order status audit permission missing');
            }
            foreach (['partner_admin', 'address_user', 'sales_rep'] as $role) {
                $sample = null;
                $user = null;
                foreach (PartnerUser::where('active', true)->where('role', $role)->orderBy('id')->limit(100)->get() as $candidate) {
                    $order = $candidate->accessibleOrdersQuery()->whereHas('season', fn ($q) => $q->visibleToPartners())->first();
                    if ($order) {
                        $sample = $order;
                        $user = $candidate;
                        break;
                    }
                }
                syncGuard($sample !== null, 'No accessible sample for role '.$role);
                $get('/partner/orders/select', $user, 'partner', (int) $sample->season_id);
                $get('/partner/orders/'.$sample->id.'/overview', $user, 'partner', (int) $sample->season_id);
                $group = Product::visibleToPartners()->where('season_id', $sample->season_id)->where('brand_id', $sample->brand_id)
                    ->where('order_sheet_type_id', $sample->order_sheet_type_id)->whereNotNull('catalog_group_name_hu')->value('catalog_group_name_hu');
                syncGuard($group !== null, 'No visible group for sample role '.$role);
                $html = $get('/partner/orders/'.$sample->id.'/catalog-groups/'.rawurlencode($group), $user, 'partner', (int) $sample->season_id);
                syncGuard(str_contains($html, 'data-order-reference-number') && str_contains($html, e($sample->reference_number)), 'Missing order reference in rendered sheet');
                if ($role === 'sales_rep' && $sample->isSubmitted() && ! (method_exists($sample, 'isLoaded') && $sample->isLoaded())) {
                    syncGuard((bool) preg_match('/data-order-header-tools[\s\S]*data-order-reopen[\s\S]*data-partner-language-tools[\s\S]*data-order-navigation/', $html), 'Reopen button is not before language selector');
                } else {
                    syncGuard(! str_contains($html, 'data-order-reopen'), 'Unexpected reopen button');
                }
            }
            DB::rollBack();
            syncWrite($audit.'/smoke-'.bin2hex(random_bytes(3)).'.json', json_encode($checks, JSON_THROW_ON_ERROR));
            echo json_encode(['status' => 'smoke_ok', 'checks' => $checks, 'business_writes_persisted' => 0, 'public_maintenance_bypassed' => false], JSON_THROW_ON_ERROR).PHP_EOL;

            return;
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
    }
    foreach ($before['fingerprints'] as $table => $fingerprint) {
        $ids = $table === 'permissions' ? ($auditPreparation['permissions'] ?? $additivePreparation['permissions'] ?? null) : null;
        $actual = $ids === [] ? ['rows' => 0, 'sha256' => hash('sha256', ''), 'columns' => $fingerprint['columns']]
            : syncFingerprint($db, $table, $ids, $fingerprint['columns']);
        syncGuard($actual === $fingerprint, 'Business data changed: '.$table);
    }
    if ($additivePreparation !== null) {
        foreach (['permissions', 'migrations'] as $table) {
            productionReleaseAdditiveRows($table, $db->query('SELECT * FROM `'.$table.'` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), $additivePreparation[$table], $additivePreparation);
        }
        $fingerprint = $additivePreparation['migration_fingerprint'];
        $actual = $additivePreparation['migrations'] === [] ? ['rows' => 0, 'sha256' => hash('sha256', ''), 'columns' => $fingerprint['columns']]
            : syncFingerprint($db, 'migrations', $additivePreparation['migrations'], $fingerprint['columns']);
        syncGuard($actual === $fingerprint, 'Existing production migration records changed');
        $expectedTables = [...$before['tables'], ...$additivePreparation['tables']];
        $actualTables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        sort($expectedTables);
        sort($actualTables);
        syncGuard($expectedTables === $actualTables, 'Unexpected production schema');
        foreach ($additivePreparation['tables'] as $table) {
            if (($additivePreparation['references'] ?? false) && in_array($table, ['order_reference_counters', 'order_reference_changes'], true)) {
                continue; // Populated rows must match the frozen plan exactly, below.
            } elseif (($additivePreparation['erp_api'] ?? false) && $table === 'erp_order_api_settings') {
                preorderErpApiInitialSettingsValidate($db->query('SELECT id, is_enabled, endpoint_url, authorization_header, revision, updated_by FROM erp_order_api_settings')->fetchAll(PDO::FETCH_ASSOC));
            } else {
                syncGuard((int) $db->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn() === 0, 'Unexpected initial production data');
            }
        }
        if ($additivePreparation['references'] ?? false) {
            preorderReferencesRowsValidate($additivePreparation['reference_plan'],
                $db->query('SELECT * FROM order_reference_changes ORDER BY order_id')->fetchAll(PDO::FETCH_ASSOC),
                $db->query('SELECT * FROM order_reference_counters ORDER BY prefix')->fetchAll(PDO::FETCH_ASSOC));
            preorderReferencesSchemaVerify($db);
        }
    }
    if ($auditPreparation !== null) {
        foreach (['permissions', 'migrations'] as $table) {
            preorderAuditAddedRows($table, $db->query('SELECT * FROM `'.$table.'` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), $auditPreparation[$table], $auditPreparation['batch']);
        }
        $fingerprint = $auditPreparation['migration_fingerprint'];
        $actual = $auditPreparation['migrations'] === [] ? ['rows' => 0, 'sha256' => hash('sha256', ''), 'columns' => $fingerprint['columns']]
            : syncFingerprint($db, 'migrations', $auditPreparation['migrations'], $fingerprint['columns']);
        syncGuard($actual === $fingerprint, 'Existing migration records changed');
        $expectedTables = [...$before['tables'], 'order_status_logs'];
        $actualTables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        sort($expectedTables);
        sort($actualTables);
        syncGuard($expectedTables === $actualTables && (int) $db->query('SELECT COUNT(*) FROM order_status_logs')->fetchColumn() === 0, 'Unexpected audit schema/data changes');
    }
    $nowApplied = $db->query('SELECT migration FROM migrations ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN);
    syncGuard(array_diff($before['migrations'], $nowApplied) === [] && array_diff($nowApplied, $before['migrations'], productionReleaseMigrations($prepareOrderStatusAudit, $prepareCatalog, $prepareColumnPresets, $prepareCatalogGuards, $prepareErpApi, $prepareReferences, $prepareAddressGrants)) === [], 'Unexpected migration history changes');
    if ($prepareCatalogGuards) {
        preorderCatalogGuardsVerify($db);
        preorderCatalogGuardsProbe($db);
    }
    $files = array_map(fn ($f) => basename($f, '.php'), glob($root.'/database/migrations/*.php'));
    syncGuard(array_diff($files, $nowApplied) === [], 'Pending production migrations remain');
    if (! in_array(productionReleaseMigrations()[0], $before['migrations'], true)) {
        syncGuard((int) $db->query('SELECT COUNT(*) FROM products WHERE visible_to_partners<>1 OR visible_to_partners IS NULL')->fetchColumn() === 0, 'Existing product visibility was not preserved');
    }
    syncGuard((fileperms($root.'/public') & 0777) === $before['public_mode'], 'Public directory mode changed');
    if (is_file($root.'/config/catalog-processing.php')) {
        productionCatalogCheck($root);
        $ready = productionCatalogPaths($root)['base'].'/worker-ready';
        if (! is_file($ready)) {
            syncWrite($ready, gmdate('c'));
        }
    }
    syncRun([$php, 'artisan', 'up', '--no-interaction'], 'maintenance-up-'.bin2hex(random_bytes(3)), $root, $audit);
    $referenceCount = count($additivePreparation['reference_plan']['changes'] ?? []);
    $result = ['status' => 'verified_live', 'commit' => $expected, 'unchanged_business_tables' => count($before['fingerprints']) - (int) ($referenceCount > 0),
        'order_references_changed' => $referenceCount,
        'migrations' => count($nowApplied), 'existing_products_visible' => count($before['product_ids']), 'backup' => $audit.'/database-before.sql.gz'];
    syncWrite($audit.'/verified-'.bin2hex(random_bytes(3)).'.json', json_encode($result, JSON_THROW_ON_ERROR));
    echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    if ($downStartedHere && isset($root, $head)) {
        try {
            if (syncRead(['git', 'rev-parse', 'HEAD'], $root) === $head) {
                Artisan::call('up');
            }
        } catch (Throwable $ignored) {
        }
    }
    fwrite(STDERR, 'Production release stopped: '.($error instanceof DomainException ? $error->getMessage() : get_class($error)).PHP_EOL);
    exit(1);
}
