<?php

namespace Tests\Unit;

use DomainException;
use PHPUnit\Framework\TestCase;

class ProductionDeploymentSafetyTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (! defined('PREORDER_DEPLOY_LIBRARY_ONLY')) {
            define('PREORDER_DEPLOY_LIBRARY_ONLY', true);
        }
        if (! defined('PREORDER_PRODUCTION_LIBRARY_ONLY')) {
            define('PREORDER_PRODUCTION_LIBRARY_ONLY', true);
        }
        require_once dirname(__DIR__, 2).'/infrastructure/scripts/preorder-release.php';
        require_once dirname(__DIR__, 2).'/infrastructure/scripts/production-release.php';
        require_once dirname(__DIR__, 2).'/infrastructure/scripts/production-catalog-runtime.php';
    }

    public function test_only_the_three_reviewed_additive_migrations_are_allowed(): void
    {
        self::assertCount(3, productionReleaseMigrations());
        productionReleasePaths(array_map(fn ($name) => 'database/migrations/'.$name.'.php', productionReleaseMigrations()));
        $this->expectException(DomainException::class);
        productionReleasePaths(['database/migrations/2026_11_26_drop_orders.php']);
    }

    public function test_runtime_configuration_cannot_be_overwritten(): void
    {
        $this->expectException(DomainException::class);
        productionReleasePaths(['public/.htaccess']);
    }

    public function test_audit_migration_requires_explicit_preparation(): void
    {
        $this->expectException(DomainException::class);
        productionReleasePaths([preorderAuditMigrationPath()]);
    }

    public function test_explicit_preparation_only_adds_the_reviewed_audit_migration(): void
    {
        self::assertCount(4, productionReleaseMigrations(true));
        self::assertSame([basename(preorderAuditMigrationPath(), '.php')], array_values(array_diff(productionReleaseMigrations(true), productionReleaseMigrations())));
        productionReleasePaths([preorderAuditMigrationPath()], true);
        preorderAuditMigrationValidate(file_get_contents(dirname(__DIR__, 2).'/'.preorderAuditMigrationPath()));
        $this->expectException(DomainException::class);
        productionReleasePaths(['database/migrations/unreviewed.php'], true);
    }

    public function test_audit_preparation_still_rejects_configuration_changes(): void
    {
        $this->expectException(DomainException::class);
        productionReleasePaths([preorderAuditMigrationPath(), '.env.production'], true);
    }

    public function test_dependencies_require_separate_review(): void
    {
        $this->expectException(DomainException::class);
        productionReleasePaths(['composer.lock']);
    }

    public function test_nas_staging_entrypoint_still_rejects_production(): void
    {
        $this->expectException(DomainException::class);
        preorderReleaseTarget('Production');
    }

    public function test_catalogue_and_column_preset_migrations_require_separate_explicit_flags(): void
    {
        $allowed = productionReleaseMigrations(false, true, true);
        self::assertCount(5, $allowed);
        productionReleasePaths([preorderCatalogMigrationPath(), preorderColumnPresetsMigrationPath()], false, true, true);
        preorderCatalogMigrationValidate(file_get_contents(dirname(__DIR__, 2).'/'.preorderCatalogMigrationPath()));
        preorderColumnPresetsMigrationValidate(file_get_contents(dirname(__DIR__, 2).'/'.preorderColumnPresetsMigrationPath()));
        $this->expectException(DomainException::class);
        productionReleasePaths([preorderCatalogMigrationPath()], false, false, true);
    }

    public function test_new_options_do_not_allow_other_migrations_or_audit_combination(): void
    {
        $this->expectException(DomainException::class);
        productionReleasePaths(['database/migrations/unreviewed.php'], false, true, true);
    }

    public function test_audit_cannot_be_combined_with_catalogue_preparation(): void
    {
        $this->expectException(DomainException::class);
        productionReleasePaths([], true, true, true);
    }

    public function test_additive_production_schema_allows_only_the_reviewed_rows(): void
    {
        $preparation = ['catalog' => true, 'batch' => 42, 'names' => [basename(preorderCatalogMigrationPath(), '.php'), basename(preorderColumnPresetsMigrationPath(), '.php')]];
        productionReleaseAdditiveRows('permissions', [['id' => 1], ['id' => 2, 'name' => 'Process:Catalog', 'guard_name' => 'web'], ['id' => 3, 'name' => 'Apply:Catalog', 'guard_name' => 'web']], [1], $preparation);
        productionReleaseAdditiveRows('migrations', [
            ['id' => 1], ['id' => 2, 'migration' => $preparation['names'][0], 'batch' => 42], ['id' => 3, 'migration' => $preparation['names'][1], 'batch' => 42],
        ], [1], $preparation);
        $this->expectException(DomainException::class);
        productionReleaseAdditiveRows('migrations', [['id' => 2, 'migration' => 'unreviewed', 'batch' => 42]], [], $preparation);
    }

    public function test_column_presets_alone_cannot_add_a_permission(): void
    {
        $this->expectException(DomainException::class);
        productionReleaseAdditiveRows('permissions', [['id' => 1, 'name' => 'Unexpected']], [], ['catalog' => false]);
    }

    public function test_catalog_delete_migration_is_only_allowed_with_explicit_option(): void
    {
        self::assertCount(4, productionReleaseMigrations(false, false, false, true));
        productionReleasePaths([preorderCatalogGuardsMigrationPath()], false, false, false, true);
        $this->expectException(DomainException::class);
        productionReleasePaths([preorderCatalogGuardsMigrationPath()]);
    }

    public function test_catalog_delete_migration_cannot_be_combined_with_other_schema_preparation(): void
    {
        $this->expectException(DomainException::class);
        productionReleasePaths([], false, false, true, true);
    }

    public function test_production_worker_is_separate_and_only_points_to_production(): void
    {
        $root = '/home/szeganet/preorder-production-git';
        self::assertSame($root.'/storage/app/private/catalog-runtime/venv/bin/python', productionCatalogPaths($root)['python']);
        $line = productionCatalogCronLine($root);
        self::assertStringContainsString('# preorder-catalog-production', $line);
        self::assertStringNotContainsString('staging', $line);
        $this->expectException(DomainException::class);
        productionCatalogPaths('/home/szeganet/preorder-staging-releases/20261029-561a247');
    }

    public function test_erp_api_schema_is_rejected_without_its_explicit_production_option(): void
    {
        $this->expectException(DomainException::class);
        productionReleasePaths([preorderErpApiMigrationPath()]);
    }

    public function test_erp_api_option_only_admits_the_pinned_migration(): void
    {
        $allowed = productionReleaseMigrations(prepareErpApi: true);
        self::assertCount(4, $allowed);
        self::assertSame([basename(preorderErpApiMigrationPath(), '.php')], array_values(array_diff($allowed, productionReleaseMigrations())));
        preorderErpApiMigrationValidate(file_get_contents(dirname(__DIR__, 2).'/'.preorderErpApiMigrationPath()));
        productionReleasePaths([preorderErpApiMigrationPath(), 'app/Models/Order.php'], prepareErpApi: true);
        $this->expectException(DomainException::class);
        productionReleasePaths([preorderErpApiMigrationPath(), 'database/migrations/unreviewed.php'], prepareErpApi: true);
    }

    public function test_erp_api_option_cannot_enable_environment_changes(): void
    {
        $this->expectException(DomainException::class);
        productionReleasePaths([preorderErpApiMigrationPath(), '.env'], prepareErpApi: true);
    }

    public function test_erp_api_option_cannot_be_combined_with_other_schema_preparations(): void
    {
        foreach (['prepareOrderStatusAudit', 'prepareCatalog', 'prepareColumnPresets', 'prepareCatalogGuards'] as $option) {
            try {
                productionReleasePaths([], ...[$option => true, 'prepareErpApi' => true]);
                self::fail('ERP API preparation must be isolated: '.$option);
            } catch (DomainException $e) {
                self::assertStringContainsString('separately', $e->getMessage());
            }
        }
    }

    public function test_erp_api_production_preparation_preserves_rows_and_only_adds_its_two_permissions(): void
    {
        $preparation = ['catalog' => false, 'erp_api' => true, 'batch' => 42, 'names' => [basename(preorderErpApiMigrationPath(), '.php')]];
        $rows = [['id' => 1], ['id' => 2, 'name' => 'View:ErpOrderApiSettings', 'guard_name' => 'web'], ['id' => 3, 'name' => 'Update:ErpOrderApiSettings', 'guard_name' => 'web']];
        productionReleaseAdditiveRows('permissions', $rows, [1], $preparation);
        productionReleaseAdditiveRows('migrations', [['id' => 2, 'migration' => $preparation['names'][0], 'batch' => 42]], [], $preparation);
        $this->expectException(DomainException::class);
        $rows[] = ['id' => 4, 'name' => 'Unexpected', 'guard_name' => 'web'];
        productionReleaseAdditiveRows('permissions', $rows, [1], $preparation);
    }

    public function test_production_erp_api_preparation_never_copies_staging_credentials(): void
    {
        $template = file_get_contents(dirname(__DIR__, 2).'/infrastructure/scripts/production-release.php');
        self::assertStringContainsString('preorderErpApiInitialSettingsValidate(', $template);
        self::assertStringContainsString("\$get('/admin/erp-order-api-settings', \$admin)", $template);
        self::assertStringNotContainsString('Http::post', $template);
        preorderErpApiInitialSettingsValidate([['id' => 1, 'is_enabled' => 0, 'revision' => 1, 'endpoint_url' => null, 'authorization_header' => null, 'updated_by' => null]]);
        $this->expectException(DomainException::class);
        preorderErpApiInitialSettingsValidate([['id' => 1, 'is_enabled' => 1, 'revision' => 1, 'endpoint_url' => 'https://test.example', 'authorization_header' => 'secret', 'updated_by' => null]]);
    }

    public function test_production_template_libraries_assemble_without_duplicate_imports(): void
    {
        $root = dirname(__DIR__, 2).'/infrastructure/scripts/';
        $common = file_get_contents($root.'preorder-release.php');
        $common = preg_replace('/^use [^\r\n]+;\r?\n/m', '', substr($common, 0, strpos($common, "if (defined('PREORDER_DEPLOY_LIBRARY_ONLY'))")));
        $catalog = preg_replace('/^<\?php\s*declare\(strict_types=1\);/', '', file_get_contents($root.'catalog-runtime.php'));
        $production = preg_replace('/^use [^\r\n]+;\r?\n/m', '', substr(file_get_contents($root.'production-catalog-runtime.php'), 5));
        $assembled = $common.$catalog.$production.substr(file_get_contents($root.'production-release.php'), 5);
        self::assertSame(1, substr_count($assembled, 'use Symfony\\Component\\Process\\Process;'));
        self::assertNotEmpty(token_get_all($assembled, TOKEN_PARSE));
    }

    public function test_references_and_address_grants_need_their_individual_explicit_flags(): void
    {
        $allowed = productionReleaseMigrations(prepareReferences: true, prepareAddressGrants: true);
        self::assertSame([basename(preorderReferencesMigrationPath(), '.php'), basename(preorderAddressGrantsMigrationPath(), '.php')],
            array_values(array_diff($allowed, productionReleaseMigrations())));
        productionReleasePaths([preorderReferencesMigrationPath(), preorderAddressGrantsMigrationPath()], prepareReferences: true, prepareAddressGrants: true);
        foreach ([preorderReferencesMigrationPath(), preorderAddressGrantsMigrationPath()] as $path) {
            try {
                productionReleasePaths([$path]);
                self::fail('Migration was allowed without its option');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(DomainException::class);
        productionReleasePaths([preorderAddressGrantsMigrationPath()], prepareReferences: true);
    }

    public function test_reference_and_grant_options_cannot_allow_unreviewed_migrations_or_configuration_changes(): void
    {
        foreach (['database/migrations/unreviewed.php', '.env', 'public/.htaccess', 'composer.lock'] as $path) {
            try {
                productionReleasePaths([$path], prepareReferences: true, prepareAddressGrants: true);
                self::fail('Unreviewed production path accepted');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_reference_and_grant_pair_is_isolated_from_other_preparations(): void
    {
        foreach (['prepareOrderStatusAudit', 'prepareCatalog', 'prepareColumnPresets', 'prepareCatalogGuards', 'prepareErpApi'] as $option) {
            try {
                productionReleasePaths([], ...[$option => true, 'prepareReferences' => true, 'prepareAddressGrants' => true]);
                self::fail('Unrelated preparation accepted');
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_reference_and_grant_additions_allow_only_two_migration_rows_and_no_permissions(): void
    {
        $preparation = ['catalog' => false, 'references' => true, 'address_grants' => true, 'batch' => 42,
            'names' => [basename(preorderReferencesMigrationPath(), '.php'), basename(preorderAddressGrantsMigrationPath(), '.php')]];
        productionReleaseAdditiveRows('permissions', [['id' => 1]], [1], $preparation);
        productionReleaseAdditiveRows('migrations', [
            ['id' => 1], ['id' => 2, 'migration' => $preparation['names'][0], 'batch' => 42],
            ['id' => 3, 'migration' => $preparation['names'][1], 'batch' => 42],
        ], [1], $preparation);
        try {
            productionReleaseAdditiveRows('migrations', [['id' => 2, 'migration' => $preparation['names'][0], 'batch' => 42]], [1], $preparation);
            self::fail('Missing migration accepted');
        } catch (DomainException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(DomainException::class);
        productionReleaseAdditiveRows('permissions', [['id' => 1], ['id' => 2, 'name' => 'Unexpected']], [1], $preparation);
    }

    public function test_production_reference_rollout_freezes_and_validates_the_plan_without_copying_test_data(): void
    {
        $template = file_get_contents(dirname(__DIR__, 2).'/infrastructure/scripts/production-release.php');
        self::assertStringContainsString('preorderReferencesBaseline($db)', $template);
        self::assertStringContainsString("array_column(\$referencePlan['changes'], 'new_reference', 'order_id')", $template);
        self::assertStringContainsString("->conversionPlan() == \$additivePreparation['reference_plan']", $template);
        self::assertStringContainsString("preorderReferencesRowsValidate(\$additivePreparation['reference_plan']", $template);
        self::assertStringContainsString('preorderReferencesSchemaVerify($db)', $template);
        self::assertStringContainsString('preorderAddressGrantsMigrationValidate(', $template);
        self::assertStringNotContainsString('RefreshStagingFromProduction', $template);
        self::assertStringNotContainsString('Http::post', $template);
    }
}
