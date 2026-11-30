<?php

namespace App\Console\Commands;

use App\Jobs\CatalogWorkerProbe;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

class CatalogDoctor extends Command
{
    protected $signature = 'catalog:doctor {--queue-probe : Check the real non-root queue worker with a synthetic PDF} {--wait=80}';

    protected $description = 'Katalógusfeldolgozó függőségek és írási jogok ellenőrzése, adatmódosítás nélkül';

    public function handle(): int
    {
        $ok = true;
        foreach (['catalog_processing_batches', 'catalog_processing_runs', 'catalog_processing_items', 'jobs'] as $table) {
            $exists = Schema::hasTable($table);
            $this->line($table.': '.($exists ? 'OK' : 'HIÁNYZIK – migrate szükséges'));
            $ok = $ok && $exists;
        }
        foreach ([storage_path('app/private'), public_path('catalog-pages'), public_path('product-images'), public_path('catalogs')] as $path) {
            $writable = is_dir($path) && is_writable($path);
            $this->line(basename($path).' írható: '.($writable ? 'OK' : 'NEM'));
            $ok = $ok && $writable;
        }
        if ($ok && $this->option('queue-probe')) {
            $nonce = bin2hex(random_bytes(32));
            $path = storage_path('app/private/catalog-runtime/probes/'.$nonce.'.json');
            CatalogWorkerProbe::dispatch($nonce)->onConnection('catalog_processing')->onQueue('catalog-processing');
            $deadline = microtime(true) + max(1, min(90, (int) $this->option('wait')));
            $proof = null;
            do {
                clearstatcache(true, $path);
                if (is_file($path)) {
                    $proof = json_decode(file_get_contents($path), true);
                    unlink($path); // Only this disposable probe's acknowledgement.
                    break;
                }
                usleep(500000);
            } while (microtime(true) < $deadline);
            $ok = self::validWorkerProof($proof, $nonce);
            $ok ? $this->info('Non-root worker + synthetic PDF render OK; uid='.$proof['uid'])
                : $this->error('No current-version non-root worker acknowledgement; restart and inspect the dedicated worker.');
        }
        try {
            $process = new Process([(string) config('catalog-processing.python'), base_path('infrastructure/catalog/process_catalog.py'), '--check']);
            $process->setTimeout(20)->run();
            $result = json_decode($process->getOutput(), true);
            if (! $process->isSuccessful() || ! ($result['ok'] ?? false)) {
                throw new \RuntimeException;
            }
            $this->info('Python OK: pypdfium2 '.$result['pypdfium2'].'; Pillow '.$result['Pillow']);
        } catch (\Throwable) {
            $this->error('Python vagy csomaghiány. Ellenőrizze a CATALOG_PYTHON beállítást és az infrastructure/catalog/requirements.txt telepítését.');
            $ok = false;
        }
        $this->line('A worker külön indítandó: php artisan queue:work catalog_processing --queue=catalog-processing --timeout=1200 --tries=1');

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    public static function validWorkerProof(?array $proof, string $nonce): bool
    {
        return ($proof['ok'] ?? false) && ($proof['nonce'] ?? '') === $nonce && ($proof['uid'] ?? 0) > 0
            && ($proof['catalog_protocol'] ?? null) === 2 && ($proof['supports_validation'] ?? false) === true;
    }
}
