<?php

namespace App\Http\Controllers;

use App\Filament\Pages\CatalogProcessing;
use App\Models\Catalog;
use App\Models\CatalogProcessingBatch;
use App\Models\CatalogProcessingItem;
use App\Models\CatalogProcessingRun;
use App\Models\Product;
use App\Services\Catalogs\CatalogFiles;
use App\Services\Catalogs\CatalogProcessor;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class CatalogProcessingController extends Controller
{
    public function store(Request $request, CatalogProcessor $processor)
    {
        $processor->authorize($request->user('web'));
        $max = config('catalog-processing.max_upload_kb');
        $data = $request->validate(['catalog_id' => 'required|integer|exists:catalogs,id',
            'pdf' => 'required|file|mimes:pdf|max:'.$max,
            'photos' => 'nullable|array|max:'.config('catalog-processing.max_images'),
            'photos.*' => 'required|file|mimes:jpg,jpeg,png,webp|max:'.$max,
            'archive' => 'nullable|file|mimes:zip|max:'.$max,
            'expected_photos' => 'required|integer|min:0|max:'.config('catalog-processing.max_images')]);
        if ((int) $data['expected_photos'] !== count($request->file('photos', []))) {
            throw ValidationException::withMessages(['photos' => 'A szerver nem fogadta az összes kiválasztott képet. Használjon ZIP-et, vagy ellenőrizze a PHP feltöltési korlátait.']);
        }
        $batch = $processor->createBatch($request->user('web'), Catalog::findOrFail($data['catalog_id']),
            $request->file('pdf'), $request->file('photos', []), $request->file('archive'));
        $processor->start($request->user('web'), $batch, 'validation');

        return redirect(CatalogProcessing::getUrl(['batch' => $batch->id], panel: 'admin'));
    }

    public function pdf(Request $request, CatalogProcessingBatch $batch, CatalogFiles $files, CatalogProcessor $processor)
    {
        $processor->authorize($request->user('web'));
        abort_unless(is_file($files->path($batch->pdf_path)), 410, 'A feltöltött forrásfájlt törölték.');

        return response()->download($files->path($batch->pdf_path), 'katalogus-'.$batch->id.'.pdf', ['Cache-Control' => 'private, no-store']);
    }

    public function image(Request $request, CatalogProcessingItem $item, CatalogFiles $files, CatalogProcessor $processor)
    {
        $processor->authorize($request->user('web'));
        $variant = $request->query('variant', 'source');
        if ($item->kind === 'photos' && $variant === 'original') {
            $path = $files->path($item->evidence['source']['path']);
        } elseif ($item->kind === 'photos' && $variant === 'source') {
            $path = $processor->artifact($item->run, $item->evidence['preview_file']);
        } elseif ($item->kind === 'photos' && $variant === 'match') {
            $file = $item->evidence['candidates'][0]['file'] ?? null;
            abort_unless($file, 404);
            $path = $processor->artifact($item->run, $file);
        } elseif ($item->kind === 'pages') {
            $page = max(1, (int) $request->query('page', 1));
            $file = collect($item->evidence['pages'])->firstWhere('page', $page)['file'] ?? null;
            abort_unless($file, 404);
            $path = $processor->artifact($item->run, $file);
        } else {
            abort(404);
        }
        abort_unless(is_file($path), 404);
        $info = @getimagesize($path);
        abort_unless($info && in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true), 404);

        return response()->file($path, ['Content-Type' => $info['mime'], 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff']);
    }

    public function productPage(Request $request, CatalogProcessingRun $run, Product $product, CatalogProcessor $processor)
    {
        $processor->authorize($request->user('web'));
        abort_unless($run->operation === 'photos' && $processor->products($run->batch)->whereKey($product->id)->exists(), 404);
        $page = $processor->photoPage($run, $product);
        abort_unless($page, 404);
        $path = $processor->artifact($run, $page['file']);
        abort_unless(is_file($path) && hash_file('sha256', $path) === $page['sha256'], 404);

        return response()->file($path, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff']);
    }

    public function photos(Request $request, CatalogProcessingRun $run, CatalogProcessor $processor, CatalogFiles $files)
    {
        $processor->authorize($request->user('web'));
        abort_unless($run->operation === 'photos' && in_array($run->status, ['ready', 'applied'], true)
            && $run->items()->where('state', 'applied')->exists(), 404);
        $path = $files->runDirectory($run->id).'/renamed-'.Str::uuid().'.zip';
        $zip = new ZipArchive;
        abort_unless($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 500);
        foreach ($run->items()->where('state', 'applied')->get() as $item) {
            $image = public_path($item->applied['image_url']);
            abort_unless(is_file($image) && hash_file('sha256', $image) === $item->applied['sha256'], 409);
            $zip->addFile($image, basename($image));
        }
        $zip->close();

        return response()->download($path, 'termekfotok-'.$run->id.'.zip', ['Cache-Control' => 'private, no-store'])->deleteFileAfterSend(true);
    }
}
