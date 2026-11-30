<?php

namespace App\Services\Catalogs;

use App\Models\CatalogProcessingBatch;
use App\Models\CatalogProcessingRun;
use App\Models\User;
use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Deliberately never deletes published files or the database audit trail. */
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
            $directory = dirname($batch->pdf_path);
            if (! preg_match('~^catalog-processing/sources/[a-f0-9-]{36}$~D', $directory)) {
                throw ValidationException::withMessages(['catalog' => 'Nem biztonságos forráskönyvtár.']);
            }
            if (CatalogProcessingBatch::where('id', '!=', $batch->id)->where('pdf_path', 'like', $directory.'/%')->exists()) {
                throw ValidationException::withMessages(['catalog' => 'Másik munkamenet is hivatkozik erre a forráskönyvtárra.']);
            }
            $targets[] = $this->target(substr($directory, strlen('catalog-processing/')));
        }

        return ['targets' => $targets, 'bytes' => array_sum(array_column($targets, 'bytes')),
            'files' => array_sum(array_column($targets, 'files')), 'sources' => $sources];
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
        }

        return compact('relative', 'path', 'bytes', 'files');
    }
}
