<?php

namespace Tests\Unit;

use App\Console\Commands\CatalogDoctor;
use PHPUnit\Framework\TestCase;

class CatalogWorkerProofTest extends TestCase
{
    public function test_old_root_wrong_nonce_and_missing_worker_proofs_are_not_healthy(): void
    {
        $proof = ['ok' => true, 'nonce' => 'expected', 'uid' => 1000, 'catalog_protocol' => 2, 'supports_validation' => true];
        $this->assertTrue(CatalogDoctor::validWorkerProof($proof, 'expected'));
        $this->assertFalse(CatalogDoctor::validWorkerProof(null, 'expected'));
        $this->assertFalse(CatalogDoctor::validWorkerProof($proof, 'different'));
        foreach (['ok' => false, 'uid' => 0, 'catalog_protocol' => 1, 'supports_validation' => false] as $key => $invalid) {
            $this->assertFalse(CatalogDoctor::validWorkerProof(array_replace($proof, [$key => $invalid]), 'expected'));
        }
        unset($proof['catalog_protocol']);
        $this->assertFalse(CatalogDoctor::validWorkerProof($proof, 'expected'));
    }

    public function test_fixed_deployer_restarts_workers_after_cache_rebuild_before_marking_installed(): void
    {
        $script = file_get_contents(dirname(__DIR__, 2).'/infrastructure/scripts/preorder-release.php');
        $optimize = strpos($script, "'optimize', '--no-interaction'");
        $restart = strpos($script, "'queue:restart'");
        $installed = strpos($script, "syncWrite(\$audit.'/installed.json'");
        $this->assertIsInt($optimize);
        $this->assertIsInt($restart);
        $this->assertIsInt($installed);
        $this->assertLessThan($restart, $optimize);
        $this->assertLessThan($installed, $restart);
        $this->assertStringContainsString('Wait for active catalogue jobs to finish', $script);
    }
}
