<?php

namespace Tests\Unit;

use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PreorderDeploymentSafetyTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (! defined('PREORDER_DEPLOY_LIBRARY_ONLY')) {
            define('PREORDER_DEPLOY_LIBRARY_ONLY', true);
        }

        require_once dirname(__DIR__, 2).'/infrastructure/scripts/preorder-release.php';
        require_once dirname(__DIR__, 2).'/infrastructure/scripts/catalog-runtime.php';
    }

    public function test_targets_are_fixed_and_exclude_production(): void
    {
        self::assertSame('preorder_dev', preorderReleaseTarget('Nas')['database']);
        self::assertSame('szeganet_preorder_test', preorderReleaseTarget('Staging')['database']);
        $this->expectException(DomainException::class);
        preorderReleaseTarget('Production');
    }

    #[DataProvider('blockedPaths')]
    public function test_special_changes_require_separate_preparation(string $path): void
    {
        $this->expectException(DomainException::class);
        preorderReleaseCheckPaths([$path]);
    }

    public static function blockedPaths(): array
    {
        return array_map(static fn (string $path) => [$path], [
            '.env', '.env.production', 'public/.htaccess', 'public/error_log',
            'composer.json', 'composer.lock', 'package.json', 'package-lock.json',
            'yarn.lock', 'pnpm-lock.yaml', 'vite.config.js', 'resources/js/app.js',
            'resources/css/app.css', 'database/migrations/new.php',
            'infrastructure/docker/php/Dockerfile', 'infrastructure/compose.yaml',
            'docker-compose.yml', '.github/workflows/deploy.yml', '.gitmodules',
            '.codex/config.toml', '.agents/settings.json',
        ]);
    }

    public function test_routine_code_and_prebuilt_assets_are_allowed(): void
    {
        preorderReleaseCheckPaths([
            'app/Services/PricingService.php', 'resources/views/orders.blade.php',
            'public/js/admin-table-scroll.js', 'public/build/manifest.json',
            'docs/preorder-deployment.md', 'tests/Unit/ExampleTest.php',
            'infrastructure/scripts/deploy-preorder.ps1',
        ]);
        $this->addToAssertionCount(1);
    }

    public function test_audit_preparation_is_explicit_and_content_pinned(): void
    {
        $path = preorderAuditMigrationPath();
        preorderAuditMigrationValidate(file_get_contents(dirname(__DIR__, 2).'/'.$path));
        preorderReleaseCheckPaths([$path], true);
        $this->expectException(DomainException::class);
        preorderReleaseCheckPaths([$path]);
    }

    public function test_audit_preparation_cannot_allow_other_migrations(): void
    {
        $this->expectException(DomainException::class);
        preorderReleaseCheckPaths(['database/migrations/unreviewed.php'], true);
    }

    public function test_audit_preparation_rejects_modified_migration_contents(): void
    {
        $this->expectException(DomainException::class);
        preorderAuditMigrationValidate(file_get_contents(dirname(__DIR__, 2).'/'.preorderAuditMigrationPath())."\n");
    }

    public function test_only_exact_new_permission_and_migration_rows_are_allowed(): void
    {
        preorderAuditAddedRows('permissions', [['id' => 1], ['id' => 2, 'name' => 'View:OrderStatusHistory', 'guard_name' => 'web']], ['1'], 42);
        preorderAuditAddedRows('migrations', [['id' => 1, 'migration' => basename(preorderAuditMigrationPath(), '.php'), 'batch' => '42']], [], 42);
        $this->addToAssertionCount(1);
    }

    #[DataProvider('invalidAdditions')]
    public function test_unexpected_additions_stop_verification(string $table, array $rows): void
    {
        $this->expectException(DomainException::class);
        preorderAuditAddedRows($table, $rows, [], 42);
    }

    public static function invalidAdditions(): array
    {
        return [
            ['permissions', []],
            ['permissions', [['id' => 1, 'name' => 'View:Other', 'guard_name' => 'web']]],
            ['permissions', [['id' => 1, 'name' => 'View:OrderStatusHistory', 'guard_name' => 'partner']]],
            ['permissions', [['id' => 1], ['id' => 2]]],
            ['migrations', [['id' => 1, 'migration' => 'unreviewed', 'batch' => 42]]],
            ['migrations', [['id' => 1, 'migration' => '2026_11_26_090000_create_order_status_logs_table', 'batch' => 43]]],
        ];
    }

    public function test_catalogue_migration_is_explicit_content_pinned_and_not_an_audit_exception(): void
    {
        $path = preorderCatalogMigrationPath();
        preorderCatalogMigrationValidate(file_get_contents(dirname(__DIR__, 2).'/'.$path));
        preorderReleaseCheckPaths([$path], false, true);
        $this->expectException(DomainException::class);
        preorderReleaseCheckPaths([$path], true);
    }

    public function test_catalogue_option_cannot_allow_arbitrary_migrations(): void
    {
        $this->expectException(DomainException::class);
        preorderReleaseCheckPaths(['database/migrations/unreviewed.php'], false, true);
    }

    public function test_catalogue_migration_content_cannot_change_silently(): void
    {
        $this->expectException(DomainException::class);
        preorderCatalogMigrationValidate(file_get_contents(dirname(__DIR__, 2).'/'.preorderCatalogMigrationPath())."\n");
    }

    public function test_catalogue_additions_are_exactly_two_permissions_and_one_migration(): void
    {
        preorderCatalogAddedRows('permissions', [['id' => 1], ['id' => 2, 'name' => 'Process:Catalog', 'guard_name' => 'web'],
            ['id' => 3, 'name' => 'Apply:Catalog', 'guard_name' => 'web']], ['1'], 42);
        preorderCatalogAddedRows('migrations', [['id' => 1, 'migration' => basename(preorderCatalogMigrationPath(), '.php'), 'batch' => 42]], [], 42);
        $this->expectException(DomainException::class);
        preorderCatalogAddedRows('permissions', [['id' => 2, 'name' => 'Process:Catalog', 'guard_name' => 'web']], [], 42);
    }

    public function test_runtime_and_cron_can_only_target_staging_or_nas_not_production(): void
    {
        $this->assertSame('/var/www/html/storage/app/private/catalog-runtime/venv/bin/python', catalogRuntimePaths('/var/www/html')['python']);
        $line = catalogRuntimeCronLine('/home/szeganet/preorder-staging-releases/20261029-561a247');
        $this->assertStringContainsString('# preorder-catalog-staging', $line);
        $this->assertStringNotContainsString('production', $line);
        $this->expectException(DomainException::class);
        catalogRuntimePaths('/home/szeganet/preorder-production-git');
    }

    public function test_column_preset_preparation_is_explicit_and_content_pinned(): void
    {
        $path = preorderColumnPresetsMigrationPath();
        preorderColumnPresetsMigrationValidate(file_get_contents(dirname(__DIR__, 2).'/'.$path));
        preorderReleaseCheckPaths([$path], false, false, true);
        $this->expectException(DomainException::class);
        preorderReleaseCheckPaths([$path]);
    }

    public function test_column_preset_preparation_rejects_modified_migration(): void
    {
        $this->expectException(DomainException::class);
        preorderColumnPresetsMigrationValidate(file_get_contents(dirname(__DIR__, 2).'/'.preorderColumnPresetsMigrationPath())."\n");
    }

    public function test_column_preset_option_cannot_allow_another_migration(): void
    {
        $this->expectException(DomainException::class);
        preorderReleaseCheckPaths([preorderAuditMigrationPath()], false, false, true);
    }

    public function test_schema_preparation_flags_cannot_be_combined(): void
    {
        $this->expectException(DomainException::class);
        preorderReleaseCheckPaths([], false, true, true);
    }

    public function test_column_presets_allow_exactly_one_migration_and_no_new_permissions(): void
    {
        preorderColumnPresetsAddedRows('permissions', [['id' => 1]], ['1'], 42);
        preorderColumnPresetsAddedRows('migrations', [['id' => 1, 'migration' => basename(preorderColumnPresetsMigrationPath(), '.php'), 'batch' => 42]], [], 42);
        $this->expectException(DomainException::class);
        preorderColumnPresetsAddedRows('permissions', [['id' => 1, 'name' => 'Unexpected']], [], 42);
    }

    public function test_column_presets_reject_unexpected_migration_name_or_batch(): void
    {
        $this->expectException(DomainException::class);
        preorderColumnPresetsAddedRows('migrations', [['id' => 1, 'migration' => 'unreviewed', 'batch' => 42]], [], 42);
    }

    public function test_catalog_deletion_guards_require_explicit_pinned_preparation(): void
    {
        $path = preorderCatalogGuardsMigrationPath();
        preorderCatalogGuardsMigrationValidate(file_get_contents(dirname(__DIR__, 2).'/'.$path));
        preorderReleaseCheckPaths([$path], false, false, false, true);
        $this->expectException(DomainException::class);
        preorderReleaseCheckPaths([$path]);
    }

    public function test_catalog_deletion_guards_reject_modified_migration(): void
    {
        $this->expectException(DomainException::class);
        preorderCatalogGuardsMigrationValidate(file_get_contents(dirname(__DIR__, 2).'/'.preorderCatalogGuardsMigrationPath())."\n");
    }

    public function test_catalog_deletion_guards_cannot_add_permissions_or_other_migrations(): void
    {
        preorderCatalogGuardsAddedRows('permissions', [['id' => 1]], [1], 42);
        preorderCatalogGuardsAddedRows('migrations', [['id' => 2, 'migration' => basename(preorderCatalogGuardsMigrationPath(), '.php'), 'batch' => 42]], [], 42);
        $this->expectException(DomainException::class);
        preorderCatalogGuardsAddedRows('permissions', [['id' => 2]], [], 42);
    }

    public function test_catalog_deletion_guard_preparation_is_isolated(): void
    {
        $this->expectException(DomainException::class);
        preorderReleaseCheckPaths([], false, true, false, true);
    }

    public function test_erp_api_preparation_requires_its_exact_flag_and_pinned_contents(): void
    {
        $path = preorderErpApiMigrationPath();
        preorderErpApiMigrationValidate(file_get_contents(dirname(__DIR__, 2).'/'.$path));
        preorderReleaseCheckPaths([$path], prepareErpApi: true);
        $this->expectException(DomainException::class);
        preorderReleaseCheckPaths([$path]);
    }

    public function test_reference_preparation_pins_both_migration_and_service(): void
    {
        $root = dirname(__DIR__, 2);
        preorderReferencesSourceValidate(file_get_contents($root.'/'.preorderReferencesMigrationPath()),
            file_get_contents($root.'/app/Services/Orders/OrderReferenceNumbers.php'));
        preorderReleaseCheckPaths([preorderReferencesMigrationPath()], prepareReferences: true);
        $this->expectException(DomainException::class);
        preorderReferencesSourceValidate(file_get_contents($root.'/'.preorderReferencesMigrationPath()),
            file_get_contents($root.'/app/Services/Orders/OrderReferenceNumbers.php')."\n");
    }

    public function test_address_grants_require_the_exact_pinned_migration_and_explicit_flag(): void
    {
        $path = preorderAddressGrantsMigrationPath();
        preorderAddressGrantsMigrationValidate(file_get_contents(dirname(__DIR__, 2).'/'.$path));
        preorderReleaseCheckPaths([$path], prepareAddressGrants: true);
        $this->expectException(DomainException::class);
        preorderReleaseCheckPaths([$path]);
    }

    public function test_address_grants_reject_changed_migration_content(): void
    {
        $this->expectException(DomainException::class);
        preorderAddressGrantsMigrationValidate(file_get_contents(dirname(__DIR__, 2).'/'.preorderAddressGrantsMigrationPath())."\n");
    }

    public function test_address_grants_cannot_allow_another_migration(): void
    {
        $this->expectException(DomainException::class);
        preorderReleaseCheckPaths([preorderColumnPresetsMigrationPath()], prepareAddressGrants: true);
    }

    public function test_address_grants_preparation_cannot_be_combined_with_other_preparations(): void
    {
        $this->expectException(DomainException::class);
        preorderReleaseCheckPaths([], prepareReferences: true, prepareAddressGrants: true);
    }

    public function test_address_grants_allow_only_one_migration_and_no_new_permissions(): void
    {
        preorderAddressGrantsAddedRows('permissions', [['id' => 1]], [1], 42);
        preorderAddressGrantsAddedRows('migrations', [['id' => 2, 'migration' => basename(preorderAddressGrantsMigrationPath(), '.php'), 'batch' => 42]], [1], 42);
        $this->expectException(DomainException::class);
        preorderAddressGrantsAddedRows('permissions', [['id' => 2, 'name' => 'Unexpected']], [1], 42);
    }

    public function test_address_grants_reject_a_different_migration_name(): void
    {
        $this->expectException(DomainException::class);
        preorderAddressGrantsAddedRows('migrations', [['id' => 2, 'migration' => 'unreviewed', 'batch' => 42]], [], 42);
    }

    public function test_address_grants_reject_a_different_migration_batch(): void
    {
        $this->expectException(DomainException::class);
        preorderAddressGrantsAddedRows('migrations', [['id' => 2, 'migration' => basename(preorderAddressGrantsMigrationPath(), '.php'), 'batch' => 43]], [], 42);
    }

    public function test_reference_preparation_is_isolated_and_not_a_generic_migration_bypass(): void
    {
        $this->expectException(DomainException::class);
        preorderReleaseCheckPaths([preorderErpApiMigrationPath()], prepareReferences: true);
    }

    public function test_reference_preparation_cannot_be_combined_with_another_preparation(): void
    {
        $this->expectException(DomainException::class);
        preorderReleaseCheckPaths([], prepareErpApi: true, prepareReferences: true);
    }

    public function test_reference_plan_reserves_existing_numbers_and_shares_truncated_prefixes(): void
    {
        $plan = preorderReferencesPlan([
            ['id' => 3, 'partner_id' => 2, 'reference_number' => 'Long reference beyond 12', 'erp_partner_code' => 'P000035X'],
            ['id' => 1, 'partner_id' => 1, 'reference_number' => 'PRP000035007', 'erp_partner_code' => 'P000035'],
            ['id' => 2, 'partner_id' => 1, 'reference_number' => 'LEGACY-2', 'erp_partner_code' => 'P000035'],
            ['id' => 4, 'partner_id' => 1, 'reference_number' => 'KEEP-ME', 'erp_partner_code' => 'P000035'],
        ]);
        self::assertSame(['PRP000035008', 'PRP000035009'], array_column($plan['changes'], 'new_reference'));
        self::assertSame(['P000035' => 9], $plan['counters']);
        preorderReferencesRowsValidate($plan, $plan['changes'], [['prefix' => 'P000035', 'last_number' => 9]]);
        $this->expectException(DomainException::class);
        preorderReferencesRowsValidate($plan, $plan['changes'], [['prefix' => 'P000035', 'last_number' => 8]]);
    }

    public function test_reference_capacity_failure_is_read_only(): void
    {
        $this->expectException(DomainException::class);
        preorderReferencesPlan([
            ['id' => 1, 'partner_id' => 1, 'reference_number' => 'PRP000035999', 'erp_partner_code' => 'P000035'],
            ['id' => 2, 'partner_id' => 1, 'reference_number' => 'LEGACY-2', 'erp_partner_code' => 'P000035'],
        ]);
    }

    public function test_reference_preparation_adds_no_permissions_and_only_its_exact_migration(): void
    {
        preorderReferencesAddedRows('permissions', [['id' => 1]], [1], 42);
        preorderReferencesAddedRows('migrations', [['id' => 1], ['id' => 2,
            'migration' => basename(preorderReferencesMigrationPath(), '.php'), 'batch' => 42]], [1], 42);
        $this->expectException(DomainException::class);
        preorderReferencesAddedRows('permissions', [['id' => 1], ['id' => 2]], [1], 42);
    }

    public function test_reference_fingerprint_allows_only_the_planned_reference_changes(): void
    {
        if (! in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('SQLite is required for the local fingerprint harness.');
        }
        $db = new class('sqlite::memory:') extends \PDO
        {
            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
            {
                if (str_starts_with($query, 'SHOW KEYS')) {
                    $query = "SELECT 'id' AS Column_name, 1 AS Seq_in_index";
                } elseif (str_starts_with($query, 'SHOW COLUMNS')) {
                    $query = "SELECT name FROM pragma_table_info('orders')";
                }

                return parent::query($query);
            }
        };
        $db->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, reference_number TEXT, status TEXT, sordid INTEGER)');
        $db->exec("INSERT INTO orders VALUES (1,'LEGACY-1','loaded',331332),(2,'CUSTOM','draft',NULL)");
        $expected = syncFingerprint($db, 'orders', referenceChanges: [1 => 'PRP000035001']);
        self::assertSame('LEGACY-1', $db->query('SELECT reference_number FROM orders WHERE id=1')->fetchColumn());
        $db->exec("UPDATE orders SET reference_number='PRP000035001' WHERE id=1");
        self::assertSame($expected, syncFingerprint($db, 'orders'));
        $db->exec('UPDATE orders SET sordid=999 WHERE id=1');
        self::assertNotSame($expected, syncFingerprint($db, 'orders'));
    }

    public function test_erp_api_preparation_rejects_modified_migration(): void
    {
        $this->expectException(DomainException::class);
        preorderErpApiMigrationValidate(file_get_contents(dirname(__DIR__, 2).'/'.preorderErpApiMigrationPath())."\n");
    }

    public function test_erp_api_preparation_does_not_allow_other_migrations(): void
    {
        $this->expectException(DomainException::class);
        preorderReleaseCheckPaths([preorderAuditMigrationPath()], prepareErpApi: true);
    }

    public function test_erp_api_preparation_cannot_be_combined_with_other_flags(): void
    {
        $this->expectException(DomainException::class);
        preorderReleaseCheckPaths([], prepareCatalogGuards: true, prepareErpApi: true);
    }

    public function test_erp_api_adds_only_two_exact_permissions_and_one_migration(): void
    {
        preorderErpApiAddedRows('permissions', [['id' => 1], ['id' => 2, 'name' => 'View:ErpOrderApiSettings', 'guard_name' => 'web'],
            ['id' => 3, 'name' => 'Update:ErpOrderApiSettings', 'guard_name' => 'web']], [1], 42);
        preorderErpApiAddedRows('migrations', [['id' => 1], ['id' => 2, 'migration' => basename(preorderErpApiMigrationPath(), '.php'), 'batch' => 42]], [1], 42);
        $this->expectException(DomainException::class);
        preorderErpApiAddedRows('permissions', [['id' => 2, 'name' => 'View:ErpOrderApiSettings', 'guard_name' => 'web']], [], 42);
    }

    public function test_erp_api_rejects_another_migration_batch(): void
    {
        $this->expectException(DomainException::class);
        preorderErpApiAddedRows('migrations', [['id' => 1, 'migration' => basename(preorderErpApiMigrationPath(), '.php'), 'batch' => 43]], [], 42);
    }

    #[DataProvider('invalidErpApiInitialSettings')]
    public function test_erp_api_must_start_disabled_without_endpoint_or_secret(array $overrides): void
    {
        $row = ['id' => 1, 'is_enabled' => 0, 'revision' => 1, 'endpoint_url' => null, 'authorization_header' => null, 'updated_by' => null];
        preorderErpApiInitialSettingsValidate([$row]);
        $this->expectException(DomainException::class);
        preorderErpApiInitialSettingsValidate([array_replace($row, $overrides)]);
    }

    public static function invalidErpApiInitialSettings(): array
    {
        return array_map(static fn ($row) => [$row], [['is_enabled' => 1], ['endpoint_url' => 'https://erp.example.test'],
            ['authorization_header' => 'secret'], ['revision' => 2], ['updated_by' => 1], ['id' => 2]]);
    }
}
