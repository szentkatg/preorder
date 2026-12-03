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
}
