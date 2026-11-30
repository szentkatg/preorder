<?php

namespace App\Jobs;

use App\Services\Catalogs\CatalogProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Symfony\Component\Process\Process;

class CatalogWorkerProbe implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public string $nonce) {}

    public function handle(): void
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $this->nonce)) {
            throw new \RuntimeException('Invalid worker probe');
        }
        $result = ['ok' => false, 'nonce' => $this->nonce];
        try {
            $id = new Process(['/usr/bin/id', '-u']);
            $id->setTimeout(5)->mustRun();
            $uid = (int) trim($id->getOutput());
            if ($uid === 0) {
                throw new \RuntimeException('Root worker is not allowed');
            }
            foreach ([storage_path('app/private/catalog-processing'), public_path('catalog-pages'),
                public_path('product-images'), public_path('catalogs')] as $directory) {
                if (! is_dir($directory) || ! is_writable($directory)) {
                    throw new \RuntimeException('Output permissions missing');
                }
            }
            $process = new Process([(string) config('catalog-processing.python'), base_path('infrastructure/catalog/process_catalog.py'), '--self-test']);
            $process->setTimeout(45)->mustRun();
            $python = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            if (! ($python['ok'] ?? false)) {
                throw new \RuntimeException('Python render failed');
            }
            $result += ['uid' => $uid, 'python' => $python, 'catalog_protocol' => 2,
                'supports_validation' => array_key_exists('validation', CatalogProcessor::OPERATIONS)];
            $result['ok'] = true;
        } catch (\Throwable $error) {
            $result['error'] = get_class($error);
            report($error);
        }
        $path = storage_path('app/private/catalog-runtime/probes/'.$this->nonce.'.json');
        file_put_contents($path, json_encode($result, JSON_THROW_ON_ERROR), LOCK_EX);
        chmod($path, 0640);
    }
}
