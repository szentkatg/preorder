<?php

namespace App\Services\Catalogs;

use App\Jobs\ProcessCatalog;
use App\Models\Catalog;
use App\Models\CatalogProcessingBatch;
use App\Models\CatalogProcessingItem;
use App\Models\CatalogProcessingRun;
use App\Models\ColorImage;
use App\Models\Product;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

class CatalogProcessor
{
    public const OPERATIONS = [
        'validation' => '0. Modellkódok ismétlődésének ellenőrzése',
        'photos' => '1. Termékfotók párosítása és átnevezése',
        'metadata' => '2. Katalógusoldalak, csoportok, sorrend és exkluzivitás',
        'pages' => '3. Oldalankénti JPG-k készítése',
        'urls' => '4. Fotóhivatkozások ellenőrzése és frissítése',
    ];

    public function __construct(private CatalogFiles $files) {}

    public function authorize(User $user, bool $apply = false): void
    {
        abort_unless($user->canAccessPanel(Filament::getPanel('admin')), 403);
        Gate::forUser($user)->authorize('Process:Catalog');
        if ($apply) {
            Gate::forUser($user)->authorize('Apply:Catalog');
        }
    }

    public function createBatch(User $user, Catalog $catalog, UploadedFile $pdf, array $photos, ?UploadedFile $zip): CatalogProcessingBatch
    {
        $this->authorize($user);
        $directory = 'catalog-processing/sources/'.Str::uuid();
        $path = $this->files->path($directory);
        if (! mkdir($path, 0700, true)) {
            throw new CatalogProcessingException('A munkamappa nem hozható létre.');
        }
        try {
            $pdfPath = $directory.'/source.pdf';
            $stream = fopen($pdf->getRealPath(), 'rb');
            $header = fread($stream, 1024);
            fclose($stream);
            if (! str_contains($header, '%PDF-')) {
                $this->invalid('Nem PDF fájl.');
            }
            if (! copy($pdf->getRealPath(), $this->files->path($pdfPath))) {
                throw new CatalogProcessingException('A PDF nem menthető.');
            }
            $images = $this->files->storeImages($directory, $photos, $zip);

            return CatalogProcessingBatch::create(['catalog_id' => $catalog->id, 'created_by' => $user->id,
                'name' => Str::limit($pdf->getClientOriginalName(), 200, ''), 'pdf_path' => $pdfPath,
                'pdf_sha256' => hash_file('sha256', $this->files->path($pdfPath)),
                'context' => $this->context($catalog), 'images' => $images]);
        } catch (\Throwable $exception) {
            // Only the newly created private UUID directory is removed on upload failure.
            Storage::disk('local')->deleteDirectory($directory);
            throw $exception;
        }
    }

    public function products(CatalogProcessingBatch $batch): Builder
    {
        return Product::query()->where('season_id', $batch->context['season_id'])
            ->where('brand_id', $batch->context['brand_id'])
            ->where('order_sheet_type_id', $batch->context['order_sheet_type_id']);
    }

    public function recalculateMetadata(User $user, CatalogProcessingBatch $source, int $dpi = 300): CatalogProcessingRun
    {
        $this->authorize($user);
        $newBatch = null;
        try {
            return DB::transaction(function () use ($user, $source, $dpi, &$newBatch) {
                $source = CatalogProcessingBatch::whereKey($source->id)->lockForUpdate()->firstOrFail();
                $catalog = Catalog::whereKey($source->catalog_id)->lockForUpdate()->firstOrFail();
                foreach (['season_id', 'brand_id', 'order_sheet_type_id'] as $field) {
                    if ((int) $source->context[$field] !== (int) $catalog->{$field}) {
                        $this->invalid('A katalógus szezonja, márkája vagy rendelőlaptípusa megváltozott. Ehhez töltsön fel új munkamenetet.');
                    }
                }
                if (CatalogProcessingRun::whereIn('status', ['queued', 'running', 'applying'])
                    ->whereHas('batch', fn ($query) => $query->where('catalog_id', $catalog->id)->where('pdf_sha256', $source->pdf_sha256))->exists()) {
                    $this->invalid('Ehhez a PDF-hez már folyamatban van egy művelet. Várja meg a befejezést.');
                }
                try {
                    $this->files->verifyPdf($source);
                } catch (CatalogProcessingException $exception) {
                    $this->invalid($exception->getMessage());
                }
                // A private PDF-only copy keeps cleanup independent of the old
                // photo workflow, without uploading or duplicating the photos.
                $newBatch = $this->createBatch($user, $catalog,
                    new UploadedFile($this->files->path($source->pdf_path), $source->name, 'application/pdf', null, true), [], null);
                if ($newBatch->pdf_sha256 !== $source->pdf_sha256) {
                    $this->invalid('A feltöltött PDF másolás közben megváltozott.');
                }
                $run = $this->start($user, $newBatch, 'metadata', $dpi);
                $run->update(['settings' => $run->settings + ['source_batch_id' => $source->id,
                    'source_page_offset' => $source->context['page_offset']]]);

                return $run;
            });
        } catch (\Throwable $exception) {
            if ($newBatch && ! CatalogProcessingBatch::whereKey($newBatch->id)->exists()) {
                // Only this operation's newly created UUID directory is removed.
                Storage::disk('local')->deleteDirectory(dirname($newBatch->pdf_path));
            }
            throw $exception;
        }
    }

    public function start(User $user, CatalogProcessingBatch $batch, string $operation, int $dpi = 300): CatalogProcessingRun
    {
        $this->authorize($user);
        if (! is_file($this->files->path($batch->pdf_path))) {
            $this->invalid('A munkamenet forrásfájljait már törölték. Töltsön fel új munkamenetet.');
        }
        if (! isset(self::OPERATIONS[$operation]) || ! in_array($dpi, [150, 200, 300], true)) {
            $this->invalid('Érvénytelen feldolgozási művelet vagy felbontás.');
        }
        if ($operation === 'photos' && ! $batch->images) {
            $this->invalid('Ehhez a munkamenethez nincsenek feltöltött termékfotók.');
        }
        $this->assertContext($batch);
        $run = DB::transaction(function () use ($batch, $operation, $dpi, $user) {
            CatalogProcessingBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            if (! is_file($this->files->path($batch->pdf_path))) {
                $this->invalid('A forrásfájlokat törölték. Töltsön fel új munkamenetet.');
            }
            if ($batch->runs()->whereIn('status', ['queued', 'running', 'applying'])->exists()) {
                $this->invalid('Ebben a munkamenetben már folyamatban van egy művelet.');
            }

            return $batch->runs()->create(['created_by' => $user->id, 'operation' => $operation,
                'status' => 'queued', 'settings' => ['dpi' => $dpi]]);
        });
        ProcessCatalog::dispatch($run->id)->onConnection('catalog_processing')->onQueue('catalog-processing')->afterCommit();

        return $run;
    }

    public function execute(CatalogProcessingRun $run): void
    {
        if (! CatalogProcessingRun::whereKey($run->id)->where('status', 'queued')->update(['status' => 'running', 'started_at' => now()])) {
            return;
        }
        $run->refresh();
        try {
            $this->authorize(User::findOrFail($run->created_by));
            $batch = $run->batch;
            $this->assertContext($batch);
            $this->files->verifyBatch($batch);
            $directory = $this->files->runDirectory($run->id);
            $products = $this->products($batch)->with('colors')->orderBy('id')->get();
            if ($run->operation === 'urls') {
                $this->urlProposals($run, $products->pluck('id')->all());
                $result = ['warnings' => []];
            } else {
                $request = ['operation' => $run->operation, 'pdf' => $this->files->path($batch->pdf_path),
                    'output' => $directory, 'dpi' => $run->settings['dpi'],
                    'page_offset' => $batch->context['page_offset'],
                    'max_pages' => config('catalog-processing.max_pages'), 'max_pixels' => config('catalog-processing.max_pixels'),
                    'max_output_bytes' => config('catalog-processing.max_output_bytes'),
                    'products' => $products->map(fn ($p) => ['id' => $p->id, 'model_code' => $p->model_code, 'name' => $p->name_hu,
                        'catalog_page' => $p->catalog_page,
                        'colors' => $p->colors->map(fn ($c) => ['id' => $c->id, 'code' => $c->code, 'name' => $c->name_hu])->all()])->all(),
                    'images' => collect($batch->images)->map(fn ($i) => array_replace($i, ['path' => $this->files->path($i['path'])]))->all()];
                file_put_contents($directory.'/request.json', json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                $process = new Process([(string) config('catalog-processing.python'),
                    base_path('infrastructure/catalog/process_catalog.py'), '--request', $directory.'/request.json', '--result', $directory.'/result.json']);
                $process->setTimeout((int) config('catalog-processing.timeout'));
                $process->run();
                if (! $process->isSuccessful() || ! is_file($directory.'/result.json') || filesize($directory.'/result.json') > 25000000) {
                    throw new CatalogProcessingException('A PDF-feldolgozó nem fejeződött be. Ellenőrizze a Python-környezetet (pypdfium2, Pillow), a fájlokat és a méretkorlátokat.');
                }
                $result = json_decode(file_get_contents($directory.'/result.json'), true, 128, JSON_THROW_ON_ERROR);
                match ($run->operation) {
                    'validation' => $this->validationProposals($run, $result),
                    'metadata' => $this->metadataProposals($run, $result, $products),
                    'photos' => $this->photoProposals($run, $result, $products),
                    'pages' => $this->pageProposal($run, $result),
                };
            }
            $this->backgroundDiagnostics($run, $result, $products);
            $run->update(['status' => 'ready', 'finished_at' => now(), 'summary' => [
                'total' => $run->items()->count(), 'page_count' => $result['page_count'] ?? null,
                'duplicates' => $result['duplicates'] ?? [], 'checked_models' => $products->count(),
                'matched_models' => $result['matched_models'] ?? null, 'text_characters' => $result['text_characters'] ?? null,
                'contents' => $result['contents'] ?? [],
                'context_pages' => collect($result['context_pages'] ?? [])->map(fn ($page) => $page + [
                    'sha256' => hash_file('sha256', $this->artifact($run, $page['file']))])->all(),
                'product_pages' => $result['product_pages'] ?? [],
                'excluded_model_hits' => count($result['excluded_hits'] ?? []),
                'background_review_hits' => count($result['background_review_hits'] ?? []),
                'warnings' => array_slice($result['warnings'] ?? [], 0, 100)]]);
        } catch (\Throwable $exception) {
            $run->items()->delete();
            $run->update(['status' => 'failed', 'finished_at' => now(), 'error' => $this->safeError($exception)]);
            report($exception);
        }
    }

    private function validationProposals(CatalogProcessingRun $run, array $result): void
    {
        foreach ($result['duplicates'] ?? [] as $row) {
            $run->items()->create(['kind' => 'validation', 'label' => $row['model_code'], 'state' => 'diagnostic',
                'before' => [], 'proposal' => [], 'evidence' => $row]);
        }
    }

    private function backgroundDiagnostics(CatalogProcessingRun $run, array $result, $products): void
    {
        $indexed = $products->keyBy('id');
        foreach (['excluded_hits' => 'excluded', 'background_review_hits' => 'review'] as $key => $status) {
            foreach ($result[$key] ?? [] as $hit) {
                $product = $indexed->get($hit['product_id'] ?? null);
                if (! $product) {
                    continue;
                }
                $run->items()->create(['kind' => 'model_background', 'product_id' => $product->id,
                    'label' => $product->model_code.' – '.$product->name_hu, 'state' => 'diagnostic',
                    'before' => [], 'proposal' => [], 'evidence' => $hit + ['background_status' => $status]]);
            }
        }
    }

    private function metadataProposals(CatalogProcessingRun $run, array $result, $products): void
    {
        $indexed = $products->keyBy('id');
        foreach ($result['products'] ?? [] as $row) {
            $product = $indexed->get($row['product_id']);
            if (! $product) {
                continue;
            }
            $metadata = $row['metadata'] ?? [];
            $page = $metadata['catalog_page'] ?? ($row['page'] === null ? null : $row['page'] - $run->batch->context['page_offset']);
            $before = $this->productValues($product);
            $proposal = array_replace($before, ['catalog_page' => $page, 'catalog_sort' => $row['sort']]);
            if ($metadata['group'] ?? null) {
                $proposal['catalog_group_name_hu'] = $metadata['group']['name'];
                $proposal['catalog_group_sort'] = (int) $metadata['group']['sort'];
            }
            if (in_array($metadata['exclusivity']['status'] ?? null, ['recognized', 'empty'], true)) {
                $proposal['exclusivity'] = $metadata['exclusivity']['value'];
            }
            $state = $page === null ? 'missing' : (count($row['hits']) > 1 || $page <= 0 || ($metadata['issues'] ?? []) ? 'review' : ($before == $proposal ? 'unchanged' : 'proposed'));
            $run->items()->create(['kind' => 'metadata', 'product_id' => $product->id,
                'label' => $product->model_code.' – '.$product->name_hu, 'state' => $state,
                'before' => $before, 'proposal' => $proposal, 'evidence' => ['hits' => $row['hits'], 'metadata' => $metadata,
                    'note' => 'A sorrend oldalonként fentről lefelé, balról jobbra értelmezett javaslat, 10-es lépésekkel. Több előfordulásnál ellenőrzés szükséges.']]);
        }
    }

    private function photoProposals(CatalogProcessingRun $run, array $result, $products): void
    {
        $indexed = $products->keyBy('id');
        $counters = [];
        foreach ($result['photos'] ?? [] as $row) {
            $source = collect($run->batch->images)->firstWhere('key', $row['source']);
            $best = $row['best'];
            $product = $indexed->get($best['product_id'] ?? 0);
            $color = $product?->colors->firstWhere('id', $best['color_id'] ?? 0);
            $group = $product?->id.':'.$color?->id;
            $ordinal = $counters[$group] ?? 0;
            $counters[$group] = $ordinal + 1;
            $run->items()->create(['kind' => 'photos', 'label' => $source['name'],
                'product_id' => $product?->id, 'color_id' => $color?->id,
                'state' => $product && $color && ($row['method'] === 'filename' || ($best['score'] ?? 0) >= 85) ? 'review' : 'missing', 'before' => [],
                'proposal' => ['product_id' => $product?->id, 'color_id' => $color?->id, 'ordinal' => $ordinal,
                    'filename' => $product && $color ? $this->filename($product->model_code, $color->name_hu, $ordinal) : null],
                'evidence' => ['source' => $source, 'method' => $row['method'], 'score' => $best['score'] ?? null,
                    'identity' => $row['identity'] ?? [],
                    'publish_file' => $row['publish_file'], 'publish_sha256' => hash_file('sha256', $this->artifact($run, $row['publish_file'])),
                    'preview_file' => $row['preview_file'],
                    'candidates' => $row['candidates'], 'note' => 'A képi hasonlóság nem bizonyíték; ellenőrizze a modellt és a színt.']]);
        }
    }

    public function photoPage(CatalogProcessingRun $run, Product $product): ?array
    {
        if (isset($run->summary['cleanup'])) {
            return null;
        }
        $number = collect($run->summary['product_pages'] ?? [])->firstWhere('product_id', $product->id)['page'] ?? null;
        $page = collect($run->summary['context_pages'] ?? [])->firstWhere('page', $number);

        return $page ? $page + ['url' => route('admin.catalog-processing.product-page', [$run, $product])] : null;
    }

    public function assignPhoto(User $user, CatalogProcessingRun $run, int $itemId, int $productId, int $colorId): void
    {
        $this->authorize($user);
        DB::transaction(function () use ($user, $run, $itemId, $productId, $colorId) {
            $run = CatalogProcessingRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            $this->assertReady($run);
            $this->assertContext($run->batch);
            $product = $this->products($run->batch)->findOrFail($productId);
            if (! $product->colors()->whereKey($colorId)->exists()) {
                throw ValidationException::withMessages(['photoColorId' => 'Válasszon a modellhez tartozó színt.']);
            }
            $item = $run->items()->find($itemId);
            if (! $item || ! $item->isUnassignedPhoto()) {
                throw ValidationException::withMessages(['photoChoice' => 'Ezt a képet időközben már hozzárendelték. Válasszon másikat.']);
            }
            $used = $run->items()->where('kind', 'photos')->where('product_id', $productId)->where('color_id', $colorId)
                ->whereKeyNot($item->id)->whereNotIn('state', ['rolled_back'])->get()->pluck('proposal.ordinal')->all();
            $ordinal = 0;
            while (in_array($ordinal, $used, false) && $ordinal <= 999) {
                $ordinal++;
            }
            $this->editItem($user, $item, ['product_id' => $productId, 'color_id' => $colorId, 'ordinal' => $ordinal]);
        });
    }

    private function pageProposal(CatalogProcessingRun $run, array $result): void
    {
        $pages = $result['pages'] ?? [];
        if (! $pages) {
            $this->invalid('Nem készültek oldalképek.');
        }
        foreach ($pages as &$page) {
            $page['sha256'] = hash_file('sha256', $this->artifact($run, $page['file']));
        }
        $run->items()->create(['kind' => 'pages', 'label' => count($pages).' katalógusoldal', 'state' => 'proposed',
            'before' => $run->batch->catalog->only(['pdf_file', 'image_folder', 'page_offset']),
            'proposal' => ['page_count' => count($pages)], 'evidence' => ['pages' => $pages, 'dpi' => $run->settings['dpi']]]);
    }

    private function urlProposals(CatalogProcessingRun $run, array $productIds): void
    {
        $checker = app(CatalogImageUrlChecker::class);
        // Published photo packages survive later PDF-only batches. Latest accepted package wins per slot.
        $photos = CatalogProcessingItem::where('kind', 'photos')->whereIn('state', ['applied', 'superseded'])->whereNotNull('applied')->whereIn('product_id', $productIds)
            ->whereHas('run', fn ($q) => $q->whereIn('status', ['ready', 'applied']))
            ->orderByDesc('id')->get()->unique(fn ($i) => $i->product_id.':'.$i->color_id.':'.$i->proposal['ordinal'])
            ->filter(fn ($photo) => $photo->state === 'applied');
        $slots = [];
        $publishedRunExists = [];
        foreach ($photos as $photo) {
            $product = $this->products($run->batch)->find($photo->product_id);
            if (! $product || ! $product->colors()->whereKey($photo->color_id)->exists()) {
                continue;
            }
            $sort = (int) $photo->proposal['ordinal'] + 1;
            $existing = ColorImage::where('product_id', $photo->product_id)->where('color_id', $photo->color_id)->where('sort_order', $sort)->get();
            // Deleting a newer workspace must not resurrect an older package on
            // the next URL scan. The accepted master URL remains authoritative.
            if ($existing->count() === 1 && preg_match('~(?:^|/)product-images/catalog-run-([1-9][0-9]*)/~', $existing->first()->image_url, $owner)
                && (int) $owner[1] > $photo->run_id) {
                $ownerId = (int) $owner[1];
                $publishedRunExists[$ownerId] ??= CatalogProcessingRun::whereKey($ownerId)->exists();
                if (! $publishedRunExists[$ownerId]) {
                    continue;
                }
            }
            $url = $photo->applied['image_url'];
            $before = $existing->count() === 1 ? $this->imageValues($existing->first()) : [];
            $proposal = ['product_id' => $photo->product_id, 'color_id' => $photo->color_id,
                'image_url' => $url, 'sort_order' => $sort, 'active' => true];
            $check = $checker->check($url);
            $run->items()->create(['kind' => 'urls', 'product_id' => $photo->product_id, 'color_id' => $photo->color_id,
                'label' => $photo->proposal['filename'], 'before' => $before, 'proposal' => $proposal,
                'state' => $existing->count() > 1 || $check !== 'Elérhető' ? 'blocked' : ($before && collect($before)->except('id')->all() == $proposal ? 'unchanged' : 'proposed'),
                'evidence' => ['check' => $check, 'conflict_count' => $existing->count(), 'photo_item_id' => $photo->id]]);
            $slots[] = $photo->product_id.':'.$photo->color_id.':'.$sort;
        }
        foreach (ColorImage::whereIn('product_id', $productIds)->get() as $image) {
            if (in_array($image->product_id.':'.$image->color_id.':'.$image->sort_order, $slots, true)) {
                continue;
            }
            $check = $checker->check($image->image_url);
            $run->items()->create(['kind' => 'urls', 'product_id' => $image->product_id, 'color_id' => $image->color_id,
                'label' => $image->image_url, 'state' => 'diagnostic', 'before' => $this->imageValues($image),
                'proposal' => [], 'evidence' => ['check' => $check, 'note' => 'Nincs jóváhagyott új fotópárosítás ehhez a képsorrendhez.']]);
        }
    }

    public function photoReassignmentVersion(CatalogProcessingItem $item, ?array $lockedImages = null): string
    {
        $images = $lockedImages ?? ColorImage::where('product_id', $item->product_id)->where('color_id', $item->color_id)
            ->where('image_url', $item->applied['image_url'] ?? '')->orderBy('id')->get()
            ->map(fn ($image) => $this->imageValues($image))->all();

        return hash('sha256', json_encode([$item->state, $item->product_id, $item->color_id, $item->proposal, $item->applied, $images], JSON_THROW_ON_ERROR));
    }

    public function reassignPhoto(User $user, CatalogProcessingItem $item, array $data, string $version): CatalogProcessingItem
    {
        $this->authorize($user, true);

        return DB::transaction(function () use ($user, $item, $data, $version) {
            $batch = CatalogProcessingBatch::whereKey($item->run->batch_id)->lockForUpdate()->firstOrFail();
            $run = $batch->runs()->whereKey($item->run_id)->lockForUpdate()->firstOrFail();
            $item = $run->items()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $this->assertContext($batch);
            if ($item->kind !== 'photos' || $item->state !== 'applied' || ! in_array($run->status, ['ready', 'applied'], true)
                || $batch->runs()->whereIn('status', ['queued', 'running', 'applying'])->exists()) {
                $this->invalid('Csak alkalmazott fotó rendelhető át, ha a munkamenetben nincs futó művelet.');
            }
            if (! hash_equals($this->photoReassignmentVersion($item), $version)) {
                $this->invalid('A hozzárendelés vagy a képhivatkozás közben megváltozott. Nyissa meg újra a módosítást.');
            }
            $values = validator(['edit' => $data], [
                'edit.product_id' => 'required|integer|min:1', 'edit.color_id' => 'required|integer|min:1',
                'edit.ordinal' => 'required|integer|min:0|max:999', 'edit.confirm_reassignment' => 'accepted',
            ], ['edit.confirm_reassignment.accepted' => 'Erősítse meg az alkalmazott hozzárendelés módosítását.'])->validate()['edit'];
            $product = $this->products($batch)->lockForUpdate()->find($values['product_id']);
            if (! $product) {
                throw ValidationException::withMessages(['edit.product_id' => 'A modell nem tartozik ehhez a katalógushoz.']);
            }
            $color = $product->colors()->find($values['color_id']);
            if (! $color) {
                throw ValidationException::withMessages(['edit.color_id' => 'A szín nem tartozik a választott modellhez.']);
            }
            $ordinal = (int) $values['ordinal'];
            if ($item->product_id == $product->id && $item->color_id == $color->id && $ordinal === (int) $item->proposal['ordinal']) {
                $this->invalid('Válasszon másik modellt, színt vagy képsorszámot.');
            }
            if (ColorImage::where('product_id', $product->id)->where('color_id', $color->id)->where('sort_order', $ordinal + 1)->lockForUpdate()->exists()
                || $run->items()->where('kind', 'photos')->whereKeyNot($item->id)->where('product_id', $product->id)->where('color_id', $color->id)
                    ->whereNotIn('state', ['rolled_back', 'superseded'])->where('proposal->ordinal', $ordinal)->exists()) {
                throw ValidationException::withMessages(['edit.ordinal' => 'Ez a képpozíció már foglalt. Válasszon másik képsorszámot.']);
            }
            $oldUrl = $item->applied['image_url'] ?? '';
            if (! preg_match('~^product-images/catalog-run-'.(int) $run->id.'/[A-Z0-9_]+\.jpg$~D', $oldUrl)) {
                $this->invalid('A közzétett fotó hivatkozása nem ellenőrizhető.');
            }
            $source = realpath(public_path($oldUrl));
            $publicRoot = realpath(public_path());
            if (! $source || ! $publicRoot || ! str_starts_with($source, $publicRoot.DIRECTORY_SEPARATOR)
                || is_link(public_path($oldUrl)) || ! is_file($source)
                || hash_file('sha256', $source) !== ($item->applied['sha256'] ?? null)) {
                $this->invalid('A közzétett fotó hiányzik vagy megváltozott. Az áthelyezés nem végezhető el.');
            }
            $linked = ColorImage::where('product_id', $item->product_id)->where('color_id', $item->color_id)
                ->where('image_url', $oldUrl)->orderBy('id')->lockForUpdate()->get();
            if (! hash_equals($this->photoReassignmentVersion($item, $linked->map(fn ($image) => $this->imageValues($image))->all()), $version)) {
                $this->invalid('A képhivatkozás közben megváltozott. Nyissa meg újra a módosítást.');
            }
            if ($linked->count() > 1 || ($linked->first() && (int) $linked->first()->sort_order !== (int) $item->proposal['ordinal'] + 1)) {
                $this->invalid('A régi fotó több vagy eltérő képpozícióban szerepel. Előbb ellenőrizze a képhivatkozásokat.');
            }
            $oldImage = $linked->first();
            $urlItems = CatalogProcessingItem::where('kind', 'urls')->where('evidence->photo_item_id', $item->id)->lockForUpdate()->get();
            $previous = $urlItems->where('state', 'applied')->sortByDesc('id')->first();
            if ($oldImage && $previous) {
                $this->assertSame($previous->applied, $this->imageValues($oldImage));
            }
            if ($oldImage) {
                Gate::forUser($user)->authorize($previous?->before ? 'update' : 'delete', $oldImage);
                Gate::forUser($user)->authorize('create', ColorImage::class);
            }
            $proposal = ['product_id' => $product->id, 'color_id' => $color->id, 'ordinal' => $ordinal,
                'filename' => $this->filename($product->model_code, $color->name_hu, $ordinal)];
            $url = 'product-images/catalog-run-'.$run->id.'/'.$proposal['filename'];
            $this->publishFile($source, $url);
            $evidence = $item->evidence;
            $evidence['reassignment'] = ['previous_item_id' => $item->id, 'user_id' => $user->id, 'at' => now()->toIso8601String(),
                'previous_image' => $oldImage ? $this->imageValues($oldImage) : null];
            $replacement = $run->items()->create(['kind' => 'photos', 'label' => $item->label, 'product_id' => $product->id,
                'color_id' => $color->id, 'state' => 'applied', 'before' => [], 'proposal' => $proposal,
                'evidence' => $evidence, 'applied' => ['image_url' => $url, 'sha256' => $item->applied['sha256']]]);
            if ($oldImage) {
                $previous?->before ? $oldImage->update(collect($previous->before)->except('id')->all()) : $oldImage->delete();
                $image = ColorImage::create(['product_id' => $product->id, 'color_id' => $color->id,
                    'image_url' => $url, 'sort_order' => $ordinal + 1, 'active' => true]);
                $audit = $batch->runs()->create(['operation' => 'urls', 'status' => 'applied', 'created_by' => $user->id,
                    'applied_by' => $user->id, 'applied_at' => now(), 'finished_at' => now(),
                    'settings' => [], 'summary' => ['reassignment_of' => $item->id, 'total' => 1]]);
                $audit->items()->create(['kind' => 'urls', 'product_id' => $product->id, 'color_id' => $color->id,
                    'label' => $proposal['filename'], 'state' => 'applied', 'before' => [],
                    'proposal' => collect($this->imageValues($image))->except('id')->all(), 'applied' => $this->imageValues($image),
                    'evidence' => ['photo_item_id' => $replacement->id, 'reassignment_of' => $item->id]]);
            }
            foreach ($urlItems as $urlItem) {
                if ($urlItem->state !== 'rolled_back') {
                    $urlItem->update(['state' => 'superseded', 'evidence' => array_replace($urlItem->evidence ?? [], ['reassigned_to_photo' => $replacement->id])]);
                }
            }
            $item->update(['state' => 'superseded', 'evidence' => array_replace($item->evidence ?? [], ['reassigned_to_photo' => $replacement->id])]);
            $summary = $run->summary ?? [];
            $summary['reassignments'][] = ['previous_item_id' => $item->id, 'new_item_id' => $replacement->id, 'user_id' => $user->id, 'at' => now()->toIso8601String()];
            $summary['total'] = $run->items()->count();
            $run->update(['summary' => $summary]);

            return $replacement;
        });
    }

    public function editItem(User $user, CatalogProcessingItem $item, array $data): void
    {
        $this->authorize($user);
        DB::transaction(function () use ($item, $data, $user) {
            $run = CatalogProcessingRun::whereKey($item->run_id)->lockForUpdate()->firstOrFail();
            $this->assertReady($run);
            $item->refresh();
            if (in_array($item->state, ['applied', 'rolled_back', 'superseded'], true)) {
                $this->invalid('Már alkalmazott javaslat nem szerkeszthető.');
            }
            $this->assertContext($run->batch);
            $evidence = $item->evidence;
            $evidence['edits'] = array_slice(array_merge($evidence['edits'] ?? [], [[
                'user_id' => $user->id, 'at' => now()->toIso8601String(), 'previous_proposal' => $item->proposal,
            ]]), -100);
            if ($item->kind === 'metadata') {
                $values = validator($data, ['catalog_page' => 'required|integer|min:1|max:10000',
                    'catalog_sort' => 'required|integer|min:0|max:100000',
                    'catalog_group_name_hu' => 'sometimes|nullable|string|max:255',
                    'catalog_group_sort' => 'sometimes|required|integer|min:0|max:100000',
                    'exclusivity' => 'sometimes|nullable|string|max:100'])->validate();
                $product = $this->products($run->batch)->lockForUpdate()->findOrFail($item->product_id);
                $pdfPage = (int) $values['catalog_page'] + $run->batch->context['page_offset'];
                if ($run->summary['page_count'] ?? null) {
                    if ($pdfPage < 1 || $pdfPage > $run->summary['page_count']) {
                        $this->invalid('A megadott katalógusoldal az oldaleltolással együtt a PDF-en kívülre mutat.');
                    }
                }
                $values = $this->metadataValues($values);
                // Old previews only snapshot page/sort. Newly edited fields get a
                // baseline now; never refresh an existing stale-data snapshot.
                $before = array_replace($this->productValues($product, array_keys($values)), $item->before);
                $evidence['manual_metadata'] = true;
                $item->update(['before' => $before, 'proposal' => array_replace($item->proposal, $values), 'state' => 'proposed', 'evidence' => $evidence]);
            } elseif ($item->kind === 'photos') {
                $values = validator(['edit' => $data], [
                    'edit.product_id' => 'bail|required|integer|min:1',
                    'edit.color_id' => 'bail|required|integer|min:1',
                    'edit.ordinal' => 'bail|required|integer|min:0|max:999',
                ], [
                    'edit.product_id.required' => 'Válasszon modellt.',
                    'edit.product_id.integer' => 'Válasszon érvényes modellt.',
                    'edit.product_id.min' => 'Válasszon érvényes modellt.',
                    'edit.color_id.required' => 'Válasszon színt a kijelölt modellhez.',
                    'edit.color_id.integer' => 'Válasszon érvényes színt a kijelölt modellhez.',
                    'edit.color_id.min' => 'Válasszon érvényes színt a kijelölt modellhez.',
                    'edit.ordinal.required' => 'Adja meg a képsorszámot.',
                    'edit.ordinal.integer' => 'A képsorszám 0 és 999 közötti egész szám legyen.',
                    'edit.ordinal.min' => 'A képsorszám 0 és 999 közötti egész szám legyen.',
                    'edit.ordinal.max' => 'A képsorszám 0 és 999 közötti egész szám legyen.',
                ])->validate()['edit'];
                $product = $this->products($run->batch)->find($values['product_id']);
                if (! $product) {
                    throw ValidationException::withMessages(['edit.product_id' => 'A kiválasztott modell nem érhető el ebben a katalógusban. Válasszon másik modellt.']);
                }
                $color = $product->colors()->find($values['color_id']);
                if (! $color) {
                    throw ValidationException::withMessages(['edit.color_id' => 'A kiválasztott szín nem tartozik a kijelölt modellhez, vagy már nem elérhető. Válasszon másik színt.']);
                }
                $proposal = ['product_id' => $product->id, 'color_id' => $color->id, 'ordinal' => (int) $values['ordinal'],
                    'filename' => $this->filename($product->model_code, $color->name_hu, (int) $values['ordinal'])];
                $item->update(['product_id' => $product->id, 'color_id' => $color->id, 'proposal' => $proposal, 'state' => 'proposed', 'evidence' => $evidence]);
            } else {
                $this->invalid('Ez a javaslat itt nem szerkeszthető.');
            }
        });
    }

    public function requestApply(User $user, CatalogProcessingRun $run, array $ids, bool $acceptUncertainPhotos = false): void
    {
        $this->authorize($user, true);
        DB::transaction(function () use ($run, $ids, $user, $acceptUncertainPhotos) {
            CatalogProcessingBatch::whereKey($run->batch_id)->lockForUpdate()->firstOrFail();
            if ($run->batch->runs()->whereIn('status', ['queued', 'running', 'applying'])->exists()) {
                $this->invalid('Ebben a munkamenetben már folyamatban van egy művelet.');
            }
            $run = CatalogProcessingRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            $this->assertReady($run);
            $ids = array_values(array_unique(array_map('intval', $ids)));
            $items = $run->items()->whereIn('id', $ids)->get();
            if (! $ids || $items->count() !== count($ids) || $items->contains(fn ($i) => ! $i->isApplicable())) {
                $this->invalid('Csak az adott futás érvényes, kijelölt javaslatai alkalmazhatók.');
            }
            $uncertainIds = $items->filter(fn ($item) => $item->isUncertainPhotoWithTarget())->pluck('id')->all();
            if ($uncertainIds && ! $acceptUncertainPhotos) {
                $this->invalid('A kijelölt fotók között nincs biztos találat státuszú párosítás is van. Ellenőrizze és külön erősítse meg az elfogadást.');
            }
            $run->update(['status' => 'applying', 'applied_by' => $user->id,
                'settings' => array_replace($run->settings, ['selected_ids' => $ids, 'accepted_uncertain_photo_ids' => $uncertainIds])]);
        });
        ProcessCatalog::dispatch($run->id, true)->onConnection('catalog_processing')->onQueue('catalog-processing');
    }

    public function apply(CatalogProcessingRun $run): void
    {
        try {
            DB::transaction(function () use ($run) {
                $catalog = Catalog::whereKey($run->batch->catalog_id)->lockForUpdate()->firstOrFail();
                $run = CatalogProcessingRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
                if ($run->status !== 'applying') {
                    return;
                }
                $user = User::findOrFail($run->applied_by);
                $this->authorize($user, true);
                $this->assertContext($run->batch);
                $this->files->verifyBatch($run->batch);
                $items = $run->items()->whereIn('id', $run->settings['selected_ids'])->lockForUpdate()->get();
                if ($items->count() !== count(array_unique($run->settings['selected_ids'])) || $items->contains(fn ($item) => ! $item->isApplicable()
                    || ($item->isUncertainPhotoWithTarget() && ! in_array($item->id, $run->settings['accepted_uncertain_photo_ids'] ?? [], true)))) {
                    $this->invalid('A kijelölt javaslatok megváltoztak vagy hiányzik a bizonytalan fotópárosítás elfogadása.');
                }
                $names = [];
                foreach ($items as $item) {
                    if ($item->kind === 'metadata') {
                        $product = $this->products($run->batch)->lockForUpdate()->findOrFail($item->product_id);
                        Gate::forUser($user)->authorize('update', $product);
                        $this->assertSame($item->before, $this->productValues($product, array_keys($item->before)));
                        if ($item->evidence['metadata']['page_mapping_conflict'] ?? false) {
                            $this->invalid('A nyomtatott oldalszám nem egyezik az oldaleltolással. Javítsa a katalógus oldaleltolását, majd válassza az „Újraszámítás a jelenlegi oldaleltolással” gombot.');
                        }
                        if (! isset($item->proposal['catalog_page'], $item->proposal['catalog_sort']) || $item->proposal['catalog_page'] < 1) {
                            $this->invalid('Hiányzó vagy érvénytelen oldalszám.');
                        }
                        $proposal = $this->metadataValues($item->proposal);
                        if (array_diff_key($item->before, $proposal) || array_diff_key($proposal, $item->before)) {
                            $this->invalid('A javaslat és az előnézeti mentés mezői eltérnek. Készítsen új előnézetet.');
                        }
                        $product->update($proposal);
                        $item->update(['applied' => $this->productValues($product, array_keys($proposal)), 'state' => 'applied']);
                    } elseif ($item->kind === 'photos') {
                        $product = $this->products($run->batch)->findOrFail($item->product_id);
                        $color = $product->colors()->findOrFail($item->color_id);
                        $name = $this->filename($product->model_code, $color->name_hu, $item->proposal['ordinal']);
                        if ($name !== $item->proposal['filename']) {
                            $this->invalid('A modellkód vagy színnév megváltozott az előnézet óta. Készítsen új javaslatot.');
                        }
                        if (in_array($name, $names, true)) {
                            $this->invalid('Két kijelölt fotó azonos célnevet kapna. Módosítsa a képsorszámot.');
                        }
                        $names[] = $name;
                        // Worker re-encodes EXIF-oriented/transparent sources on a white background.
                        $destination = $this->artifact($run, $item->evidence['publish_file']);
                        if (! is_file($destination) || hash_file('sha256', $destination) !== $item->evidence['publish_sha256']) {
                            $this->invalid('A fotó előnézeti változata hiányzik vagy megváltozott.');
                        }
                        $relative = 'product-images/catalog-run-'.$run->id.'/'.$name;
                        $this->publishFile($destination, $relative);
                        $evidence = $item->evidence;
                        if ($item->isUncertainPhotoWithTarget()) {
                            $evidence['uncertain_acceptance'] = ['user_id' => $user->id, 'at' => now()->toIso8601String(),
                                'original_state' => $item->state, 'score' => $evidence['score'] ?? null];
                        }
                        $item->update(['applied' => ['image_url' => $relative, 'sha256' => hash_file('sha256', $destination)], 'state' => 'applied', 'evidence' => $evidence]);
                    } elseif ($item->kind === 'pages') {
                        Gate::forUser($user)->authorize('update', $catalog);
                        $this->assertSame($item->before, $catalog->only(['pdf_file', 'image_folder', 'page_offset']));
                        $folder = 'generated-catalog-'.$catalog->id.'-run-'.$run->id;
                        foreach ($item->evidence['pages'] as $page) {
                            $source = $this->artifact($run, $page['file']);
                            if (hash_file('sha256', $source) !== $page['sha256']) {
                                $this->invalid('Az előnézeti oldalkép megváltozott. Generálja újra.');
                            }
                            $this->publishFile($source, 'catalog-pages/'.$folder.'/'.$page['file']);
                        }
                        $pdf = 'catalogs/generated-run-'.$run->id.'.pdf';
                        $this->publishFile($this->files->path($run->batch->pdf_path), $pdf);
                        $catalog->update(['image_folder' => $folder, 'pdf_file' => $pdf]);
                        $item->update(['applied' => $catalog->only(['pdf_file', 'image_folder', 'page_offset']), 'state' => 'applied']);
                    } elseif ($item->kind === 'urls') {
                        $product = $this->products($run->batch)->lockForUpdate()->findOrFail($item->product_id);
                        if (! $product->colors()->whereKey($item->color_id)->exists()) {
                            $this->invalid('A szín már nem tartozik a termékhez.');
                        }
                        $matches = ColorImage::where('product_id', $item->product_id)->where('color_id', $item->color_id)
                            ->where('sort_order', $item->proposal['sort_order'])->lockForUpdate()->get();
                        if ($matches->count() > 1) {
                            $this->invalid('Ütköző képsorrend a törzsben.');
                        }
                        $image = $matches->first();
                        $this->assertSame($item->before, $image ? $this->imageValues($image) : []);
                        Gate::forUser($user)->authorize($image ? 'update' : 'create', $image ?? ColorImage::class);
                        if (app(CatalogImageUrlChecker::class)->check($item->proposal['image_url']) !== 'Elérhető') {
                            $this->invalid('Az új kép nem elérhető.');
                        }
                        $image ??= new ColorImage;
                        $image->fill($item->proposal)->save();
                        $item->update(['applied' => $this->imageValues($image), 'state' => 'applied']);
                    }
                }
                $remaining = $run->items()->pendingCandidates()->get(['id', 'kind', 'state', 'product_id', 'color_id', 'proposal'])
                    ->filter(fn ($item) => $item->isApplicable())->count();
                $summary = $run->summary ?? [];
                $summary['last_application'] = ['at' => now()->toIso8601String(), 'user_id' => $user->id,
                    'count' => $items->count(), 'remaining' => $remaining, 'ids' => $items->pluck('id')->all()];
                $summary['applications'][] = $summary['last_application'];
                $run->update(['status' => $remaining ? 'ready' : 'applied', 'applied_at' => now(), 'error' => null, 'summary' => $summary]);
            }, 1);
        } catch (\Throwable $exception) {
            $run->refresh()->update(['status' => 'ready', 'error' => $this->safeError($exception)]);
            report($exception);
        }
    }

    public function rollback(User $user, CatalogProcessingRun $run): void
    {
        $this->authorize($user, true);
        DB::transaction(function () use ($run, $user) {
            $catalog = Catalog::whereKey($run->batch->catalog_id)->lockForUpdate()->firstOrFail();
            $run = CatalogProcessingRun::whereKey($run->id)->lockForUpdate()->firstOrFail();
            if (! in_array($run->status, ['ready', 'applied'], true) || ! $run->items()->where('state', 'applied')->exists()) {
                $this->invalid('Ez a futás nem vonható vissza.');
            }
            foreach ($run->items()->where('state', 'applied')->orderByDesc('id')->lockForUpdate()->get() as $item) {
                if ($item->kind === 'metadata') {
                    $product = $this->products($run->batch)->lockForUpdate()->findOrFail($item->product_id);
                    Gate::forUser($user)->authorize('update', $product);
                    $this->assertSame($item->applied, $this->productValues($product, array_keys($item->applied)));
                    $product->update($this->metadataValues($item->before));
                } elseif ($item->kind === 'pages') {
                    Gate::forUser($user)->authorize('update', $catalog);
                    $this->assertSame($item->applied, $catalog->only(['pdf_file', 'image_folder', 'page_offset']));
                    $catalog->update($item->before);
                } elseif ($item->kind === 'urls') {
                    $image = ColorImage::lockForUpdate()->findOrFail($item->applied['id']);
                    Gate::forUser($user)->authorize($item->before ? 'update' : 'delete', $image);
                    $this->assertSame($item->applied, $this->imageValues($image));
                    $item->before ? $image->update(collect($item->before)->except('id')->all()) : $image->delete();
                } elseif ($item->kind === 'photos') {
                    // Keep files; never break URLs that have already been accepted separately.
                    if (ColorImage::where('image_url', $item->applied['image_url'])->exists()) {
                        $this->invalid('A fotó már szerepel a törzsben. Előbb vonja vissza a fotóhivatkozások frissítését.');
                    }
                }
                $item->update(['state' => 'rolled_back']);
            }
            $summary = $run->summary;
            $summary['rollback'] = ['user_id' => $user->id, 'at' => now()->toIso8601String()];
            $run->update(['status' => 'rolled_back', 'summary' => $summary]);
        });
    }

    public function artifact(CatalogProcessingRun $run, string $name): string
    {
        if (! preg_match('/^[a-zA-Z0-9_-]+\.(jpg|json)$/D', $name)) {
            $this->invalid('Érvénytelen feldolgozott fájlnév.');
        }

        return $this->files->runDirectory($run->id).'/'.$name;
    }

    public function filename(string $model, string $color, int $ordinal): string
    {
        $model = preg_replace('/[^A-Z0-9]/', '', Str::upper(Str::ascii($model)));
        $color = trim(preg_replace('/[^A-Z0-9]+/', '_', Str::upper(Str::ascii($color))), '_');
        if (! $model || ! $color || strlen($model.'_'.$color) > 180) {
            $this->invalid('A modellkódból/színnévből nem képezhető biztonságos fájlnév.');
        }

        return $model.'_'.$color.($ordinal ? '_'.$ordinal : '').'.jpg';
    }

    private function publishFile(string $source, string $relative): void
    {
        // Destination comes solely from IDs and strictly generated names, never the upload name.
        if (! preg_match('~^(product-images/catalog-run-\d+/[A-Z0-9_]+\.jpg|catalog-pages/generated-catalog-\d+-run-\d+/page-\d+\.jpg|catalogs/generated-run-\d+\.pdf)$~D', $relative)) {
            $this->invalid('Érvénytelen publikálási cél.');
        }
        $path = public_path($relative);
        if (is_file($path)) {
            if (hash_file('sha256', $path) !== hash_file('sha256', $source)) {
                $this->invalid('A verziózott célfájl már létezik eltérő tartalommal.');
            }

            return;
        }
        if (! is_dir(dirname($path)) && ! mkdir(dirname($path), 0755, true) && ! is_dir(dirname($path))) {
            throw new CatalogProcessingException('A publikus célmappa nem írható.');
        }
        if (! copy($source, $path.'.tmp') || ! rename($path.'.tmp', $path)) {
            throw new CatalogProcessingException('A fájl nem publikálható.');
        }
    }

    private function context(Catalog $catalog): array
    {
        return array_map('intval', $catalog->only(['season_id', 'brand_id', 'order_sheet_type_id', 'page_offset']));
    }

    private function assertContext(CatalogProcessingBatch $batch): void
    {
        $this->assertSame($batch->context, $this->context($batch->catalog()->firstOrFail()));
    }

    private function productValues(Product $product, ?array $keys = null): array
    {
        $values = ['catalog_page' => $product->catalog_page === null ? null : (int) $product->catalog_page,
            'catalog_sort' => $product->catalog_sort === null ? null : (int) $product->catalog_sort,
            'catalog_group_name_hu' => $product->catalog_group_name_hu,
            'catalog_group_sort' => (int) $product->catalog_group_sort, 'exclusivity' => $product->exclusivity];

        return $keys === null ? $values : array_intersect_key($values, array_flip($keys));
    }

    private function metadataValues(array $values): array
    {
        $result = [];
        foreach (['catalog_page', 'catalog_sort', 'catalog_group_name_hu', 'catalog_group_sort', 'exclusivity'] as $key) {
            if (array_key_exists($key, $values)) {
                $result[$key] = in_array($key, ['catalog_page', 'catalog_sort', 'catalog_group_sort'], true)
                    ? ($values[$key] === null ? null : (int) $values[$key])
                    : (blank($values[$key]) ? null : trim($values[$key]));
            }
        }

        return $result;
    }

    private function imageValues(ColorImage $image): array
    {
        return ['id' => $image->id, 'product_id' => $image->product_id, 'color_id' => $image->color_id,
            'image_url' => $image->image_url, 'sort_order' => (int) $image->sort_order, 'active' => (bool) $image->active];
    }

    private function assertReady(CatalogProcessingRun $run): void
    {
        if (! in_array($run->status, ['ready', 'applied'], true) || isset($run->summary['cleanup'])) {
            $this->invalid('Csak elkészült, még nem alkalmazott előnézet módosítható.');
        }
    }

    private function assertSame(array $expected, array $actual): void
    {
        if ($expected != $actual) {
            $this->invalid('Az előnézet óta megváltoztak az adatok. Készítsen új előnézetet; nem írunk felül közben végzett módosítást.');
        }
    }

    private function safeError(\Throwable $exception): string
    {
        return $exception instanceof ValidationException ? collect($exception->errors())->flatten()->first()
            : ($exception instanceof AuthorizationException ? 'Nincs jogosultság a művelethez.'
                : ($exception instanceof CatalogProcessingException
                    ? Str::limit($exception->getMessage(), 500) : 'A művelet nem hajtható végre. Ellenőrizze a feldolgozó naplóját.'));
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['catalog' => $message]);
    }
}
