<?php

namespace App\Services\Catalogs;

use App\Models\CatalogProcessingBatch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class CatalogFiles
{
    public function path(string $relative): string
    {
        if (! preg_match('~^catalog-processing/[a-zA-Z0-9/_\-.]+$~D', $relative)
            || str_contains($relative, '..')) {
            throw ValidationException::withMessages(['catalog' => 'Érvénytelen fájlhivatkozás.']);
        }

        return Storage::disk('local')->path($relative);
    }

    public function runDirectory(int $runId): string
    {
        $path = $this->path('catalog-processing/runs/'.$runId);
        if (! is_dir($path) && ! mkdir($path, 0700, true) && ! is_dir($path)) {
            throw new CatalogProcessingException('A feldolgozási mappa nem hozható létre.');
        }

        return $path;
    }

    public function storeImages(string $directory, array $uploads, ?UploadedFile $zip): array
    {
        $images = [];
        $bytes = 0;
        $add = function (string $file, string $name) use (&$images, &$bytes, $directory): void {
            if (count($images) >= config('catalog-processing.max_images')) {
                throw ValidationException::withMessages(['photos' => 'Túl sok termékfotó.']);
            }
            $size = filesize($file);
            $bytes += $size;
            $dimensions = @getimagesize($file);
            if ($bytes > config('catalog-processing.max_total_bytes') || ! $dimensions
                || ! in_array($dimensions['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)
                || config('catalog-processing.max_pixels') < $dimensions[0] * $dimensions[1]) {
                throw ValidationException::withMessages(['photos' => 'Érvénytelen vagy túl nagy kép / képcsomag.']);
            }
            $key = (string) Str::uuid();
            $relative = $directory.'/'.$key.'.'.['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$dimensions['mime']];
            if (! copy($file, $this->path($relative))) {
                throw new CatalogProcessingException('A kép nem menthető.');
            }
            $images[] = ['key' => $key, 'name' => Str::limit(basename(str_replace('\\', '/', $name)), 200, ''),
                'path' => $relative, 'sha256' => hash_file('sha256', $file)];
        };
        foreach ($uploads as $upload) {
            $add($upload->getRealPath(), $upload->getClientOriginalName());
        }
        if ($zip) {
            $archive = new ZipArchive;
            if ($archive->open($zip->getRealPath()) !== true) {
                throw ValidationException::withMessages(['archive' => 'Nem olvasható ZIP.']);
            }
            try {
                if ($archive->numFiles > (config('catalog-processing.max_images') * 2 + 20)) {
                    throw ValidationException::withMessages(['archive' => 'Túl sok ZIP-bejegyzés.']);
                }
                $expanded = 0;
                for ($i = 0; $i < $archive->numFiles; $i++) {
                    $stat = $archive->statIndex($i);
                    $name = $stat['name'];
                    if (preg_match('~(^/|^[a-z]:|(^|[/\\\\])\.\.([/\\\\]|$))~i', $name)) {
                        throw ValidationException::withMessages(['archive' => 'Tiltott ZIP-útvonal: '.Str::limit($name, 150)]);
                    }
                    if (str_ends_with($name, '/') || str_starts_with($name, '__MACOSX/') || basename($name) === '.DS_Store') {
                        continue;
                    }
                    $expanded += $stat['size'];
                    if (in_array(strtolower(basename(str_replace('\\', '/', $name))), ['thumb.db', 'thumbs.db', 'desktop.ini'], true)
                        && $expanded <= config('catalog-processing.max_total_bytes')) {
                        continue;
                    }
                    if ($expanded > config('catalog-processing.max_total_bytes')
                        || $stat['size'] > config('catalog-processing.max_upload_kb') * 1024
                        || ! preg_match('/\.(jpe?g|png|webp)$/iD', $name)
                        || preg_match('~(^/|^[a-z]:|(^|[/\\\\])\.\.([/\\\\]|$))~i', $name)) {
                        throw ValidationException::withMessages(['archive' => 'Nem támogatott fájl vagy túl nagy ZIP-tartalom: '.Str::limit($name, 150)]);
                    }
                    $archive->getExternalAttributesIndex($i, $system, $attributes);
                    if ((($attributes >> 16) & 0170000) === 0120000) {
                        throw ValidationException::withMessages(['archive' => 'A ZIP nem tartalmazhat szimbolikus linket.']);
                    }
                    $stream = $archive->getStream($name);
                    $temporary = $this->path($directory.'/unpack.tmp');
                    $output = fopen($temporary, 'wb');
                    try {
                        $written = stream_copy_to_stream($stream, $output, $stat['size'] + 1);
                    } finally {
                        fclose($stream);
                        fclose($output);
                    }
                    if ($written !== $stat['size']) {
                        throw ValidationException::withMessages(['archive' => 'Sérült ZIP-bejegyzés.']);
                    }
                    try {
                        $add($temporary, $name);
                    } finally {
                        @unlink($temporary);
                    }
                }
            } finally {
                $archive->close();
            }
        }

        return $images;
    }

    public function verifyPdf(CatalogProcessingBatch $batch): void
    {
        if (! is_file($this->path($batch->pdf_path))
            || hash_file('sha256', $this->path($batch->pdf_path)) !== $batch->pdf_sha256) {
            throw new CatalogProcessingException('A feltöltött PDF hiányzik vagy megváltozott.');
        }
    }

    public function verifyBatch(CatalogProcessingBatch $batch): void
    {
        $this->verifyPdf($batch);
        foreach ($batch->images as $image) {
            if (! is_file($this->path($image['path'])) || hash_file('sha256', $this->path($image['path'])) !== $image['sha256']) {
                throw new CatalogProcessingException('Egy feltöltött kép hiányzik vagy megváltozott.');
            }
        }
    }
}
