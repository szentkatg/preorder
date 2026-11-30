<?php

namespace App\Jobs;

use App\Models\CatalogProcessingRun;
use App\Services\Catalogs\CatalogProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessCatalog implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1200;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public int $runId, public bool $apply = false) {}

    public function handle(CatalogProcessor $processor): void
    {
        $run = CatalogProcessingRun::findOrFail($this->runId);
        $this->apply ? $processor->apply($run) : $processor->execute($run);
    }

    public function failed(?\Throwable $exception): void
    {
        CatalogProcessingRun::whereKey($this->runId)->whereIn('status', ['queued', 'running', 'applying'])
            ->update(['status' => 'failed', 'error' => 'A háttérfeladat megszakadt. Ellenőrizze a workert, majd indítson új futást.', 'finished_at' => now()]);
    }
}
