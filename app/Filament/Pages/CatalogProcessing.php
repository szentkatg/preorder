<?php

namespace App\Filament\Pages;

use App\Models\Catalog;
use App\Models\CatalogProcessingBatch;
use App\Models\CatalogProcessingRun;
use App\Models\Color;
use App\Models\ColorImage;
use App\Models\Product;
use App\Services\Catalogs\CatalogCleanup;
use App\Services\Catalogs\CatalogFiles;
use App\Services\Catalogs\CatalogProcessor;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\WithPagination;

class CatalogProcessing extends Page
{
    use WithPagination;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-book-open';

    protected static string|\UnitEnum|null $navigationGroup = 'Törzsadatok';

    protected static ?string $title = 'Katalógus feldolgozása';

    protected string $view = 'filament.pages.catalog-processing';

    public ?int $batchId = null;

    public ?int $runId = null;

    #[Locked]
    public ?int $deletingBatchId = null;

    public array $selected = [];

    public string $stateFilter = '';

    public string $search = '';

    public int $perPage = 50;

    public string $sortBy = 'id';

    public string $sortDirection = 'asc';

    #[Locked]
    public bool $editingAppliedPhoto = false;

    #[Locked]
    public ?string $editingVersion = null;

    #[Locked]
    public ?int $photoProductId = null;

    public ?int $photoColorId = null;

    public string $photoSearch = '';

    public int $dpi = 300;

    public bool $isEditing = false;

    #[Locked]
    public ?int $editingId = null;

    public array $edit = [];

    public static function canAccess(): bool
    {
        return (bool) auth('web')->user()?->can('Process:Catalog');
    }

    public function mount(): void
    {
        $this->authorizeProcessing();
        if ($id = request()->integer('batch')) {
            $this->batchId = CatalogProcessingBatch::findOrFail($id)->id;
            $this->runId = CatalogProcessingRun::where('batch_id', $id)->latest('id')->value('id');
        }
    }

    private function authorizeProcessing(): void
    {
        app(CatalogProcessor::class)->authorize(auth('web')->user());
    }

    public function updatedBatchId(): void
    {
        $this->deletingBatchId = null;
        $this->runId = null;
        $this->selected = [];
        $this->stateFilter = '';
        $this->isEditing = false;
        $this->photoProductId = null;
        $this->search = '';
        $this->resetPage();
        $this->resetPage('backgroundPage');
        $this->resetPage('missingPage');
        $this->resetPage('photoPage');
    }

    public function updatedRunId(): void
    {
        $this->selected = [];
        $this->stateFilter = '';
        $this->isEditing = false;
        $this->photoProductId = null;
        $this->search = '';
        $this->resetPage();
        $this->resetPage('backgroundPage');
        $this->resetPage('missingPage');
        $this->resetPage('photoPage');
    }

    public function updatedStateFilter(): void
    {
        $this->selected = [];
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->selected = [];
        $this->resetPage();
        $this->resetPage('missingPage');
    }

    public function updatedPerPage(): void
    {
        if (! in_array($this->perPage, [25, 50, 100], true)) {
            $this->perPage = 50;
        }
        $this->resetPage();
        $this->resetPage('missingPage');
        $this->resetPage('photoPage');
    }

    public function updatedPhotoSearch(): void
    {
        $this->resetPage('photoPage');
    }

    public static function sortOptions(): array
    {
        return ['id' => 'Eredeti sorrend', 'label' => 'Forrásfájlnév / megnevezés',
            'model_code' => 'Modellkód', 'model_name' => 'Modellnév', 'color_name' => 'Szín', 'state' => 'Állapot'];
    }

    public function applyFilters(): void
    {
        $this->updatedSearch();
    }

    public function applyPhotoFilters(): void
    {
        $this->updatedPhotoSearch();
    }

    public function updatedSortBy(): void
    {
        if (! array_key_exists($this->sortBy, static::sortOptions())) {
            $this->sortBy = 'id';
        }
        $this->resetPage();
    }

    public function updatedSortDirection(): void
    {
        $this->sortDirection = $this->sortDirection === 'desc' ? 'desc' : 'asc';
        $this->resetPage();
    }

    public function sortItems(string $column): void
    {
        abort_unless(array_key_exists($column, static::sortOptions()), 422);
        $this->sortDirection = $this->sortBy === $column && $this->sortDirection === 'asc' ? 'desc' : 'asc';
        $this->sortBy = $column;
        $this->resetPage();
    }

    private function orderedItems($query)
    {
        $direction = $this->sortDirection === 'desc' ? 'desc' : 'asc';
        $column = array_key_exists($this->sortBy, static::sortOptions()) ? $this->sortBy : 'id';
        $expression = match ($column) {
            'model_code' => Product::select('model_code')->whereColumn('products.id', 'catalog_processing_items.product_id')->limit(1),
            'model_name' => Product::select('name_hu')->whereColumn('products.id', 'catalog_processing_items.product_id')->limit(1),
            'color_name' => Color::select('name_hu')->whereColumn('colors.id', 'catalog_processing_items.color_id')->limit(1),
            default => 'catalog_processing_items.'.$column,
        };

        return $query->orderBy($expression, $direction)->orderBy('catalog_processing_items.id');
    }

    private function filterProducts($query, string $search)
    {
        $search = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($search)));

        return $query->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereRaw("LOWER(model_code) LIKE ? ESCAPE '!'", ['%'.$search.'%'])
            ->orWhereRaw("LOWER(name_hu) LIKE ? ESCAPE '!'", ['%'.$search.'%'])));
    }

    private function filteredItems(CatalogProcessingRun $run)
    {
        $query = $run->items()->where('kind', '!=', 'model_background')
            ->when($this->stateFilter !== '', fn ($q) => $q->where('state', $this->stateFilter));
        $search = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($this->search)));
        if ($search !== '') {
            $ids = $this->filterProducts(app(CatalogProcessor::class)->products($run->batch), $this->search)->select('id');
            $filename = DB::connection()->getQueryGrammar()->wrap('proposal->filename');
            $query->where(fn ($q) => $q->whereRaw("LOWER(label) LIKE ? ESCAPE '!'", ['%'.$search.'%'])
                ->orWhereRaw("LOWER({$filename}) LIKE ? ESCAPE '!'", ['%'.$search.'%'])->orWhereIn('product_id', $ids)
                ->orWhereHas('color', fn ($colors) => $colors->whereRaw("LOWER(name_hu) LIKE ? ESCAPE '!'", ['%'.$search.'%'])
                    ->orWhereRaw("LOWER(code) LIKE ? ESCAPE '!'", ['%'.$search.'%'])));
        }

        return $query;
    }

    private function run(): CatalogProcessingRun
    {
        $this->authorizeProcessing();

        return CatalogProcessingRun::where('batch_id', $this->batchId)->findOrFail($this->runId);
    }

    public function start(string $operation): void
    {
        $this->authorizeProcessing();
        $run = app(CatalogProcessor::class)->start(auth('web')->user(), CatalogProcessingBatch::findOrFail($this->batchId), $operation, $this->dpi);
        $this->runId = $run->id;
        $this->selected = [];
        $this->stateFilter = '';
        $this->search = '';
        $this->photoProductId = null;
        $this->resetPage();
        $this->resetPage('missingPage');
        $this->resetPage('photoPage');
        Notification::make()->success()->title('Háttérfeladat létrehozva')->body('Az előnézet a feldolgozó worker futásakor készül el.')->send();
        $this->resetPage('backgroundPage');
    }

    public function recalculateMetadataAction(): Action
    {
        return Action::make('recalculateMetadata')
            ->label('Újraszámítás a jelenlegi oldaleltolással')
            ->icon('heroicon-o-arrow-path')
            ->visible(fn (): bool => $this->batchId !== null && static::canAccess())
            ->disabled(fn (): bool => CatalogProcessingRun::where('batch_id', $this->batchId)
                ->whereIn('status', ['queued', 'running', 'applying'])->exists())
            ->requiresConfirmation()
            ->modalHeading('Katalógusadatok újraszámítása')
            ->modalDescription(function (): string {
                $batch = CatalogProcessingBatch::findOrFail($this->batchId);

                return 'Oldaleltolás: '.($batch->context['page_offset'] ?? 0).' → '.(int) $batch->catalog->page_offset
                    .'. A már feltöltött PDF másolatából új, fotók nélküli munkamenet és előnézet készül. A régi futások és fotópárosítások megmaradnak. A terméktörzs csak a javaslatok későbbi alkalmazásakor változik.';
            })
            ->modalSubmitActionLabel('Új előnézet készítése')
            ->action(function (): void {
                $this->authorizeProcessing();
                $run = app(CatalogProcessor::class)->recalculateMetadata(auth('web')->user(),
                    CatalogProcessingBatch::findOrFail($this->batchId), $this->dpi);
                $this->batchId = $run->batch_id;
                $this->updatedBatchId();
                $this->runId = $run->id;
                Notification::make()->success()->title('Újraszámítás elindítva')
                    ->body('Az új munkamenet előnézete a háttérben készül. Várja meg az „Előnézet kész” állapotot, majd ellenőrizze és alkalmazza a javaslatokat.')->send();
            });
    }

    public function selectAll(): void
    {
        $this->selected = $this->filteredItems($this->run())
            ->pendingCandidates()->get(['id', 'kind', 'state', 'product_id', 'color_id', 'proposal'])
            ->filter(fn ($item) => $item->isApplicable())->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    public function togglePageSelection(bool $checked): void
    {
        $perPage = in_array($this->perPage, [25, 50, 100], true) ? $this->perPage : 50;
        $ids = $this->orderedItems($this->filteredItems($this->run()))->paginate($perPage)
            ->pluck('id')->map(fn ($id) => (string) $id)->all();
        $selected = array_map('strval', $this->selected);
        $this->selected = array_values($checked ? array_unique(array_merge($selected, $ids)) : array_diff($selected, $ids));
    }

    private function applicableSelection(array $arguments = [])
    {
        $ids = isset($arguments['item_id']) ? [(int) $arguments['item_id']] : $this->selected;

        return $this->run()->items()->whereIn('id', $ids)->get()
            ->filter(fn ($item) => $item->isApplicable());
    }

    public function applyItem(int $id): void
    {
        $run = $this->run();
        abort_unless($this->reviewable($run) && $run->items()->findOrFail($id)->isApplicable(), 409);
        app(CatalogProcessor::class)->authorize(auth('web')->user(), true);
        $this->mountAction('apply', ['item_id' => $id]);
    }

    public function editItem(int $id): void
    {
        $run = $this->run();
        $item = $run->items()->findOrFail($id);
        $applied = $item->kind === 'photos' && $item->state === 'applied';
        abort_unless($applied ? in_array($run->status, ['ready', 'applied'], true) : $this->reviewable($run), 409);
        abort_unless(in_array($item->kind, ['photos', 'metadata'], true) && ($applied || ! in_array($item->state, ['applied', 'rolled_back', 'superseded'], true)), 422);
        if ($applied) {
            app(CatalogProcessor::class)->authorize(auth('web')->user(), true);
        }
        $this->resetValidation();
        $this->editingId = $id;
        $this->edit = $item->proposal;
        $this->editingAppliedPhoto = $applied;
        $this->editingVersion = $applied ? app(CatalogProcessor::class)->photoReassignmentVersion($item) : null;
        $this->isEditing = true;
        $this->dispatch('open-modal', id: 'catalog-proposal-edit');
    }

    public function saveItem(): void
    {
        $item = $this->run()->items()->findOrFail($this->editingId);
        if ($this->editingAppliedPhoto) {
            app(CatalogProcessor::class)->reassignPhoto(auth('web')->user(), $item, $this->edit, $this->editingVersion ?? '');
            $this->selected = [];
        } else {
            app(CatalogProcessor::class)->editItem(auth('web')->user(), $item, $this->edit);
        }
        $this->resetValidation();
        $this->isEditing = false;
        $this->editingId = null;
        $this->dispatch('close-modal', id: 'catalog-proposal-edit');
        Notification::make()->success()->title($this->editingAppliedPhoto ? 'Alkalmazott fotó hozzárendelése módosítva' : 'Javaslat mentve – a törzs még nem változott')->send();
        $this->editingAppliedPhoto = false;
        $this->editingVersion = null;
    }

    public function updatedEditProductId(): void
    {
        // Colour IDs belong to one product, even when codes/names match another model.
        $this->edit['color_id'] = '';
        $this->resetValidation(['edit.product_id', 'edit.color_id']);
    }

    public function updatedEditColorId(): void
    {
        if (! $this->editingAppliedPhoto || ! $this->editingId) {
            return;
        }
        $run = $this->run();
        $item = $run->items()->findOrFail($this->editingId);
        $productId = (int) ($this->edit['product_id'] ?? 0);
        $colorId = (int) ($this->edit['color_id'] ?? 0);
        $product = app(CatalogProcessor::class)->products($run->batch)->find($productId);
        if (! $product || ! $product->colors()->whereKey($colorId)->exists()) {
            return;
        }
        if ($productId === (int) $item->product_id && $colorId === (int) $item->color_id) {
            $this->edit['ordinal'] = (int) $item->proposal['ordinal'];

            return;
        }
        $used = ColorImage::where('product_id', $productId)->where('color_id', $colorId)->pluck('sort_order')
            ->map(fn ($value) => (int) $value - 1)->all();
        $used = array_merge($used, $run->items()->where('kind', 'photos')->whereKeyNot($item->id)
            ->where('product_id', $productId)->where('color_id', $colorId)->whereNotIn('state', ['rolled_back', 'superseded'])
            ->get()->pluck('proposal.ordinal')->map(fn ($value) => (int) $value)->all());
        $ordinal = 0;
        while (in_array($ordinal, $used, true) && $ordinal < 1000) {
            $ordinal++;
        }
        $this->edit['ordinal'] = $ordinal;
    }

    public function closeEditor(): void
    {
        $this->isEditing = false;
        $this->editingId = null;
        $this->editingAppliedPhoto = false;
        $this->editingVersion = null;
        $this->dispatch('close-modal', id: 'catalog-proposal-edit');
    }

    public function findPhoto(int $productId, ?int $colorId = null): void
    {
        $run = $this->run();
        abort_unless($run->operation === 'photos' && $this->reviewable($run), 409);
        $product = app(CatalogProcessor::class)->products($run->batch)->with('colors')->findOrFail($productId);
        $this->photoProductId = $product->id;
        if ($colorId !== null) {
            abort_unless($product->colors->contains('id', $colorId), 422);
        }
        $this->photoColorId = $colorId ?? ($product->colors->count() === 1 ? $product->colors->first()->id : null);
        $this->photoSearch = '';
        $this->resetValidation();
        $this->resetPage('photoPage');
        $this->dispatch('open-modal', id: 'catalog-photo-picker');
    }

    public function choosePhoto(int $itemId): void
    {
        $run = $this->run();
        abort_unless($this->photoProductId && $run->operation === 'photos' && $this->reviewable($run), 409);
        $this->validate(['photoColorId' => 'required|integer|min:1'], ['photoColorId.required' => 'Előbb válassza ki a színt.']);
        app(CatalogProcessor::class)->assignPhoto(auth('web')->user(), $run, $itemId, $this->photoProductId, $this->photoColorId);
        $this->resetValidation();
        $this->photoProductId = null;
        $this->dispatch('close-modal', id: 'catalog-photo-picker');
        Notification::make()->success()->title('Fotó hozzárendelve a javaslatban')
            ->body('A közzétételhez alkalmazza a javaslatot, majd végezze el a 4. fotóhivatkozás műveletet.')->send();
    }

    public function closePhotoPicker(): void
    {
        $this->photoProductId = null;
        $this->dispatch('close-modal', id: 'catalog-photo-picker');
    }

    public function reviewable(CatalogProcessingRun $run): bool
    {
        return in_array($run->status, ['ready', 'applied'], true) && ! isset($run->summary['cleanup']);
    }

    public function applyAction(): Action
    {
        return Action::make('apply')->label('Kijelölt változások alkalmazása')->color('success')
            ->visible(fn () => auth('web')->user()?->can('Apply:Catalog'))
            ->disabled(fn (array $arguments) => ! $this->runId || ! $this->reviewable($this->run()) || $this->applicableSelection($arguments)->isEmpty())
            ->requiresConfirmation()->modalHeading('Alkalmazzuk a kijelölt változásokat?')
            ->modalDescription(function (array $arguments): string {
                $items = $this->applicableSelection($arguments);
                $uncertain = $items->filter(fn ($item) => $item->isUncertainPhotoWithTarget())->count();
                $skipped = isset($arguments['item_id']) ? 0 : count(array_unique($this->selected)) - $items->count();

                return $items->count().' alkalmazható javaslat kerül feldolgozásra. '
                    .($skipped ? $skipped.' kijelölt sor nem alkalmazható (például már alkalmazott vagy hibás); ezeket kihagyjuk. ' : '')
                    .($uncertain ? 'FIGYELEM: '.$uncertain.' kijelölt fotónál nincs biztos találat. Az elfogadás a javasolt modell/szín párosítást használja. Csak akkor folytassa, ha ellenőrizte ezeket. ' : '')
                    .'Csak a kijelölt javaslatok érvényesülnek. A fotóátnevezés nem írja át a képhivatkozásokat; ahhoz a 4. műveletet is el kell végezni. A partneroldali láthatóság nem változik.';
            })
            ->action(function (array $arguments): void {
                $ids = $this->applicableSelection($arguments)->pluck('id')->map(fn ($id) => (string) $id)->all();
                app(CatalogProcessor::class)->requestApply(auth('web')->user(), $this->run(), $ids, acceptUncertainPhotos: true);
                $this->selected = array_values(array_diff($this->selected, $ids));
                Notification::make()->warning()->title('A módosítások mentése folyamatban van')
                    ->body('Az adatokat a sikeres befejezésről szóló visszajelzés után ellenőrizze.')->send();
            });
    }

    public function rollbackAction(): Action
    {
        return Action::make('rollback')->label('Futás visszavonása')->color('danger')
            ->visible(fn () => auth('web')->user()?->can('Apply:Catalog') && $this->runId
                && in_array($this->run()->status, ['ready', 'applied'], true) && $this->run()->items()->where('state', 'applied')->exists())
            ->requiresConfirmation()->modalDescription('Csak akkor állítjuk vissza a régi értékeket, ha azóta nem változtak. A verziózott fájlok megmaradnak.')
            ->action(function (): void {
                app(CatalogProcessor::class)->rollback(auth('web')->user(), $this->run());
                Notification::make()->success()->title('A futás módosításai visszaállítva')->send();
            });
    }

    public function cleanRunAction(): Action
    {
        return $this->cleanupAction('cleanRun', false);
    }

    public function cleanSourcesAction(): Action
    {
        return $this->cleanupAction('cleanSources', true);
    }

    public function deleteBatchAction(): Action
    {
        return Action::make('deleteBatch')->label('Teljes munkamenet törlése')->color('danger')
            ->visible(fn (): bool => $this->batchId !== null && (bool) auth('web')->user()?->can('Apply:Catalog'))
            ->disabled(fn (): bool => ! $this->batchId || CatalogProcessingRun::where('batch_id', $this->batchId)
                ->whereIn('status', ['queued', 'running', 'applying'])->exists())
            ->requiresConfirmation()->modalHeading('Teljes munkamenet végleges törlése?')
            ->mountUsing(function (): void {
                $this->deletingBatchId = $this->batchId;
            })
            ->modalSubmitActionLabel('Munkamenet és privát fájlok törlése')
            ->modalContent(fn () => view('filament.catalogs.delete-batch', ['plan' => app(CatalogCleanup::class)
                ->previewBatch(auth('web')->user(), CatalogProcessingBatch::findOrFail($this->deletingBatchId ?? $this->batchId))]))
            ->action(function (): void {
                if (! $this->deletingBatchId || $this->deletingBatchId !== $this->batchId) {
                    throw ValidationException::withMessages(['catalog' => 'A kiválasztott munkamenet megváltozott. Nyissa meg újra a törlés megerősítését.']);
                }
                $result = app(CatalogCleanup::class)->deleteBatch(auth('web')->user(), CatalogProcessingBatch::findOrFail($this->deletingBatchId));
                if (! $result['complete']) {
                    Notification::make()->danger()->title('A munkamenet törlése nem fejeződött be')
                        ->body('A megmaradt fájlok és adatok törlése ugyanitt újrapróbálható. A közzétett képek és hozzárendelések megmaradtak.')->send();

                    return;
                }
                $this->batchId = null;
                $this->updatedBatchId();
                $this->editingId = null;
                $this->edit = [];
                Notification::make()->success()->title('A teljes munkamenet törölve')
                    ->body($result['runs'].' futás és '.$result['files'].' privát fájl törölve. A rögzített hozzárendelések és a közzétett fájlok megmaradtak.')->send();
                $this->redirect(static::getUrl());
            });
    }

    private function cleanupAction(string $name, bool $sources): Action
    {
        return Action::make($name)->label($sources ? 'Feltöltött forrásfájlok törlése' : 'Futás munkafájljainak törlése')
            ->color('danger')->visible(fn () => auth('web')->user()?->can('Apply:Catalog') && $this->runId
                && ! in_array($this->run()->status, ['queued', 'running', 'applying'], true)
                && (! $sources || isset($this->run()->summary['cleanup'])))
            ->requiresConfirmation()->modalHeading('Fájlok végleges törlése?')->modalSubmitActionLabel('Fájlok törlése')
            ->modalContent(fn () => view('filament.catalogs.cleanup', ['plan' => app(CatalogCleanup::class)->preview(auth('web')->user(), $this->run(), $sources)]))
            ->action(function () use ($sources): void {
                $result = app(CatalogCleanup::class)->clean(auth('web')->user(), $this->run(), $sources);
                $this->selected = [];
                Notification::make()->title($result['complete'] ? 'Munkafájlok törölve' : 'A takarítás nem fejeződött be')
                    ->body('A napló és a publikus képek/katalógusok megmaradtak.')
                    ->color($result['complete'] ? 'success' : 'danger')->send();
            });
    }

    protected function getViewData(): array
    {
        $this->authorizeProcessing();
        $batch = $this->batchId ? CatalogProcessingBatch::with('catalog')->findOrFail($this->batchId) : null;
        $runs = $batch?->runs()->latest('id')->get() ?? collect();
        $run = $this->runId ? $this->run() : null;
        $perPage = in_array($this->perPage, [25, 50, 100], true) ? $this->perPage : 50;
        $items = $run ? $this->orderedItems($this->filteredItems($run)->with(['product', 'color']))->paginate($perPage) : null;
        $backgroundItems = $run?->items()->where('kind', 'model_background')->orderBy('id')->paginate(50, ['*'], 'backgroundPage');
        $products = $this->isEditing && $batch ? app(CatalogProcessor::class)->products($batch)->with('colors')->orderBy('model_code')->get() : collect();
        $validation = $batch?->runs()->where('operation', 'validation')->latest('id')->first();
        $sourcesAvailable = $batch && is_file(app(CatalogFiles::class)->path($batch->pdf_path));
        $processor = app(CatalogProcessor::class);
        $missingProducts = $run?->operation === 'photos' ? Color::query()->with('product')
            ->whereIn('product_id', $processor->products($batch)->select('id'))
            ->when(trim($this->search) !== '', function ($q) use ($processor, $batch) {
                $search = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($this->search))).'%';
                $q->where(fn ($q) => $q->whereIn('product_id', $this->filterProducts($processor->products($batch), $this->search)->select('id'))
                    ->orWhereRaw("LOWER(name_hu) LIKE ? ESCAPE '!'", [$search])->orWhereRaw("LOWER(code) LIKE ? ESCAPE '!'", [$search]));
            })
            ->whereDoesntHave('images', fn ($q) => $q->whereColumn('color_images.product_id', 'colors.product_id')
                ->where('active', true)->whereNotNull('image_url')->where('image_url', '!=', ''))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('catalog_processing_items')
                ->where('run_id', $run->id)->where('kind', 'photos')->whereNotIn('state', ['rolled_back', 'superseded'])
                ->whereColumn('catalog_processing_items.product_id', 'colors.product_id')
                ->whereColumn('catalog_processing_items.color_id', 'colors.id'))
            ->orderBy(Product::select('model_code')->whereColumn('products.id', 'colors.product_id')->limit(1))
            ->orderBy('sort_order')->orderBy('code')->orderBy('id')->paginate($perPage, ['*'], 'missingPage') : null;
        $photoProduct = $run && $this->photoProductId ? $processor->products($batch)->with('colors')->find($this->photoProductId) : null;
        $freePhotos = $photoProduct ? $run->items()->unassignedPhotos()->with('product')
            ->when(trim($this->photoSearch) !== '', fn ($q) => $q->whereRaw("LOWER(label) LIKE ? ESCAPE '!'",
                ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($this->photoSearch))).'%']))
            ->orderByRaw('CASE WHEN product_id = ? THEN 0 ELSE 1 END', [$photoProduct->id])
            ->orderBy('id')->paginate($perPage, ['*'], 'photoPage') : null;
        $photoContext = $photoProduct ? $processor->photoPage($run, $photoProduct) : null;

        return compact('batch', 'runs', 'run', 'items', 'products', 'validation', 'sourcesAvailable', 'backgroundItems',
            'missingProducts', 'photoProduct', 'freePhotos', 'photoContext') + [
                'batches' => CatalogProcessingBatch::with('catalog')->latest('id')->limit(100)->get(),
                'catalogs' => Catalog::with(['season', 'brand', 'orderSheetType'])->orderByDesc('id')->get(),
                'operations' => CatalogProcessor::OPERATIONS,
            ];
    }

    public static function stateLabel(string $state): string
    {
        return ['queued' => 'Feldolgozásra vár', 'running' => 'Feldolgozás folyamatban', 'ready' => 'Előnézet kész',
            'applying' => 'Alkalmazás folyamatban', 'applied' => 'Alkalmazva', 'failed' => 'Hiba', 'rolled_back' => 'Visszavonva',
            'proposed' => 'Javaslat', 'review' => 'Ellenőrizendő', 'missing' => 'Nincs biztos találat',
            'unchanged' => 'Változatlan', 'blocked' => 'Ütközés / hibás cél', 'diagnostic' => 'Csak ellenőrzés', 'superseded' => 'Új hozzárendeléssel felváltva'][$state] ?? $state;
    }
}
