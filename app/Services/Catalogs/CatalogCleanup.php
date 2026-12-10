<?php

namespace App\Services\Catalogs;

use App\Models\CatalogProcessingBatch;
use App\Models\CatalogProcessingRun;
use App\Models\User;
use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Private workspace cleanup; published/master files are never deletion targets. */
class CatalogCleanup
{
    public function __construct(private CatalogProcessor $processor) {}

    public function preview(User $user, CatalogProcessingRun $run, bool $sources = false): array
    {
        $this->processor->authorize($user, true);
        $run->refresh();
        $batch = $run->batch()->firstOrFail();
        if ($batch->runs()->whereIn('status', ['queued', 'running', 'applying'])->exists()) {
            throw ValidationException::withMessages(['catalog' => 'A munkamenetben háttérfeladat fut vagy várakozik. Takarítás csak a befejezés után lehetséges.']);
        }
        $targets = [$this->target('runs/'.$run->id)];
        if ($sources) {
            // Shared sources must not disappear from other reviewable previews.
            if ($batch->runs()->where('id', '!=', $run->id)->get()->contains(fn ($other) => ! isset($other->summary['cleanup']))) {
                throw ValidationException::withMessages(['catalog' => 'Előbb törölje a munkamenet többi futásának munkafájljait is. A forrásokat több futás használja.']);
            }
            $targets[] = $this->sourceTarget($batch);
        }

        return ['targets' => $targets, 'bytes' => array_sum(array_column($targets, 'bytes')),
            'files' => array_sum(array_column($targets, 'files')), 'sources' => $sources];
    }

    public function previewBatch(User $user, CatalogProcessingBatch $batch): array
    {
        $this->processor->authorize($user, true);
        $batch->refresh();
        $runs = $batch->runs()->orderBy('id')->get();
        if ($runs->contains(fn ($run) => in_array($run->status, ['queued', 'running', 'applying'], true))) {
            throw ValidationException::withMessages(['catalog' => 'A munkamenetben háttérfeladat fut vagy várakozik. A teljes törlés csak a befejezés után lehetséges.']);
        }
        // Resolve every target before the first removal. No public path is accepted here.
        $targets = $runs->map(fn ($run) => $this->target('runs/'.$run->id))->all();
        $targets[] = $this->sourceTarget($batch);

        return ['batch_id' => $batch->id, 'name' => $batch->name, 'runs' => $runs->count(),
            'items' => $runs->isEmpty() ? 0 : DB::table('catalog_processing_items')->whereIn('run_id', $runs->pluck('id'))->count(),
            'targets' => $targets, 'bytes' => array_sum(array_column($targets, 'bytes')),
            'files' => array_sum(array_column($targets, 'files'))];
    }

    public function deleteBatch(User $user, CatalogProcessingBatch $batch): array
    {
        $this->processor->authorize($user, true);

        return DB::transaction(function () use ($user, $batch) {
            $batch = CatalogProcessingBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            $runs = $batch->runs()->orderBy('id')->lockForUpdate()->get();
            $plan = $this->previewBatch($user, $batch);
            $result = ['batch_id' => $batch->id, 'runs' => $plan['runs'], 'items' => $plan['items'],
                'bytes' => $plan['bytes'], 'files' => $plan['files'], 'complete' => false];
            // Filesystem changes cannot be rolled back. A failed operation must leave
            // all surviving previews unavailable, with the batch retained for retry.
            foreach ($runs as $run) {
                $summary = $run->summary ?? [];
                $summary['cleanup'] = ['at' => now()->toIso8601String(), 'user_id' => $user->id,
                    'sources' => true, 'batch_deletion' => true, 'complete' => false];
                $run->update(['summary' => $summary]);
            }
            try {
                foreach ($plan['targets'] as $target) {
                    $fresh = $this->target($target['relative']);
                    if (is_dir($fresh['path']) && ! File::deleteDirectory($fresh['path'])) {
                        throw new CatalogProcessingException('A munkamenet egyik könyvtára nem törölhető.');
                    }
                    clearstatcache(true, $fresh['path']);
                    // A recursive helper may report success but leave its empty
                    // root behind. rmdir can only remove this validated empty root.
                    if (is_dir($fresh['path'])) {
                        @rmdir($fresh['path']);
                        clearstatcache(true, $fresh['path']);
                    }
                    if (file_exists($fresh['path'])) {
                        throw new CatalogProcessingException('A munkamenet egyik könyvtára nem törlődött teljesen.');
                    }
                }
                // Savepoint: retain retry records even if a database deletion fails
                // after the private files have already been removed.
                DB::transaction(function () use ($batch) {
                    $batch->runs()->delete(); // Items are removed by their run FK cascade.
                    $batch->delete();
                });
            } catch (\Throwable $exception) {
                report($exception);
                $batch->runs()->update(['error' => 'A teljes munkamenet-törlés nem fejeződött be. A megmaradt adatokkal újrapróbálható.']);

                return $result;
            }
            Log::notice('Katalógus munkamenet végleg törölve', ['user_id' => $user->id,
                'batch_id' => $result['batch_id'], 'runs' => $result['runs'], 'items' => $result['items'],
                'files' => $result['files'], 'bytes' => $result['bytes']]);

            return array_replace($result, ['complete' => true]);
        });
    }

    private function sourceTarget(CatalogProcessingBatch $batch): array
    {
        $directory = dirname($batch->pdf_path);
        if (! preg_match('~^catalog-processing/sources/[a-f0-9-]{36}$~D', $directory)) {
            throw ValidationException::withMessages(['catalog' => 'Nem biztonságos forráskönyvtár.']);
        }
        if (CatalogProcessingBatch::where('id', '!=', $batch->id)->where('pdf_path', 'like', $directory.'/%')->exists()) {
            throw ValidationException::withMessages(['catalog' => 'Másik munkamenet is hivatkozik erre a forráskönyvtárra.']);
        }
        foreach ($batch->images ?? [] as $image) {
            $path = $image['path'] ?? '';
            if (! str_starts_with($path, $directory.'/') || str_contains($path, '..')) {
                throw ValidationException::withMessages(['catalog' => 'A feltöltött kép nem a munkamenet forráskönyvtárában van.']);
            }
        }

        return $this->target(substr($directory, strlen('catalog-processing/')));
    }

    public function clean(User $user, CatalogProcessingRun $run, bool $sources = false): array
    {
        return DB::transaction(function () use ($user, $run, $sources) {
            CatalogProcessingBatch::whereKey($run->batch_id)->lockForUpdate()->firstOrFail();
            $run = CatalogProcessingRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            $plan = $this->preview($user, $run, $sources);
            // Mark unavailable before deleting files. Even partial filesystem failure
            // must never leave an applicable preview with missing artifacts.
            $summary = $run->summary ?? [];
            $summary['cleanup'] = ['at' => now()->toIso8601String(), 'user_id' => $user->id,
                'bytes' => $plan['bytes'], 'files' => $plan['files'], 'sources' => $sources, 'complete' => false];
            $run->update(['summary' => $summary]);
            try {
                foreach ($plan['targets'] as $target) {
                    // Revalidate exact resolved target immediately before removal.
                    $fresh = $this->target($target['relative']);
                    if (is_dir($fresh['path']) && ! File::deleteDirectory($fresh['path'])) {
                        throw new CatalogProcessingException('A könyvtár nem törölhető.');
                    }
                }
            } catch (\Throwable $exception) {
                report($exception);
                $run->update(['error' => 'A takarítás részben sikerült. A megmaradt fájlok törlése újrapróbálható.']);

                return $summary['cleanup'];
            }
            $summary['cleanup']['complete'] = true;
            $run->update(['summary' => $summary, 'error' => null]);

            return $summary['cleanup'];
        });
    }

    private function target(string $relative): array
    {
        if (! preg_match('~^(runs/[1-9][0-9]*|sources/[a-f0-9-]{36})$~D', $relative)) {
            throw ValidationException::withMessages(['catalog' => 'Tiltott takarítási útvonal.']);
        }
        $root = Storage::disk('local')->path('catalog-processing');
        $path = $root.'/'.$relative;
        $ancestor = $root;
        foreach (explode('/', $relative) as $part) {
            if (is_link($ancestor)) {
                throw ValidationException::withMessages(['catalog' => 'Szimbolikus linket tartalmazó könyvtár nem takarítható.']);
            }
            $ancestor .= '/'.$part;
        }
        if (is_link($path) || (file_exists($path) && ! is_dir($path))) {
            throw ValidationException::withMessages(['catalog' => 'Nem biztonságos takarítási könyvtár.']);
        }
        $bytes = $files = 0;
        if (is_dir($path)) {
            $resolvedRoot = realpath($root);
            $resolvedPath = realpath($path);
            if (! $resolvedRoot || ! $resolvedPath || ! str_starts_with($resolvedPath, $resolvedRoot.DIRECTORY_SEPARATOR)) {
                throw ValidationException::withMessages(['catalog' => 'A törlendő könyvtár kívül esik a katalógus munkaterületén.']);
            }
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isLink()) {
                    throw ValidationException::withMessages(['catalog' => 'Szimbolikus linket tartalmazó futás nem takarítható.']);
                }
                if ($file->isFile()) {
                    $bytes += $file->getSize();
                    $files++;
                }
            }
            unset($file, $iterator);
        }

        return compact('relative', 'path', 'bytes', 'files');
    }
}
