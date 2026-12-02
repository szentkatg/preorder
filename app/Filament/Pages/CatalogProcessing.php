<?php

namespace App\Filament\Pages;

use App\Models\Catalog;
use App\Models\CatalogProcessingBatch;
use App\Models\CatalogProcessingRun;
use App\Services\Catalogs\CatalogCleanup;
use App\Services\Catalogs\CatalogFiles;
use App\Services\Catalogs\CatalogProcessor;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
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

    public array $selected = [];

    public string $stateFilter = '';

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
        $this->runId = null;
        $this->selected = [];
        $this->stateFilter = '';
        $this->isEditing = false;
        $this->resetPage();
        $this->resetPage('backgroundPage');
    }

    public function updatedRunId(): void
    {
        $this->selected = [];
        $this->stateFilter = '';
        $this->isEditing = false;
        $this->resetPage();
        $this->resetPage('backgroundPage');
    }

    public function updatedStateFilter(): void
    {
        $this->selected = [];
        $this->resetPage();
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
        $this->resetPage();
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
        $this->selected = $this->run()->items()->when($this->stateFilter !== '', fn ($q) => $q->where('state', $this->stateFilter))
            ->pendingCandidates()->get(['id', 'kind', 'state', 'product_id', 'color_id', 'proposal'])
            ->filter(fn ($item) => $item->isApplicable())->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    public function editItem(int $id): void
    {
        $run = $this->run();
        abort_unless($this->reviewable($run), 409);
        $item = $run->items()->findOrFail($id);
        abort_unless(in_array($item->kind, ['photos', 'metadata'], true) && ! in_array($item->state, ['applied', 'rolled_back'], true), 422);
        $this->editingId = $id;
        $this->edit = $item->proposal;
        $this->isEditing = true;
        $this->dispatch('open-modal', id: 'catalog-proposal-edit');
    }

    public function saveItem(): void
    {
        $item = $this->run()->items()->findOrFail($this->editingId);
        app(CatalogProcessor::class)->editItem(auth('web')->user(), $item, $this->edit);
        $this->isEditing = false;
        $this->editingId = null;
        $this->dispatch('close-modal', id: 'catalog-proposal-edit');
        Notification::make()->success()->title('Javaslat mentve – a törzs még nem változott')->send();
    }

    public function closeEditor(): void
    {
        $this->isEditing = false;
        $this->editingId = null;
        $this->dispatch('close-modal', id: 'catalog-proposal-edit');
    }

    public function reviewable(CatalogProcessingRun $run): bool
    {
        return in_array($run->status, ['ready', 'applied'], true) && ! isset($run->summary['cleanup']);
    }

    public function applyAction(): Action
    {
        return Action::make('apply')->label('Kijelölt változások alkalmazása')->color('success')
            ->visible(fn () => auth('web')->user()?->can('Apply:Catalog'))
            ->disabled(fn () => ! $this->selected || ! $this->runId || ! $this->reviewable($this->run()))
            ->requiresConfirmation()->modalHeading('Alkalmazzuk a kijelölt változásokat?')
            ->modalDescription(function (): string {
                $uncertain = $this->run()->items()->whereIn('id', $this->selected)
                    ->where('kind', 'photos')->where('state', 'missing')->count();

                return ($uncertain ? 'FIGYELEM: '.$uncertain.' kijelölt fotónál nincs biztos találat. Az elfogadás a javasolt modell/szín párosítást használja. Csak akkor folytassa, ha ellenőrizte ezeket. ' : '')
                    .'Csak a kijelölt javaslatok érvényesülnek. A fotóátnevezés nem írja át a képhivatkozásokat; ahhoz a 4. műveletet is el kell végezni. A partneroldali láthatóság nem változik.';
            })
            ->action(function (): void {
                app(CatalogProcessor::class)->requestApply(auth('web')->user(), $this->run(), $this->selected, acceptUncertainPhotos: true);
                $this->selected = [];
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
        $items = $run?->items()->where('kind', '!=', 'model_background')
            ->when($this->stateFilter !== '', fn ($q) => $q->where('state', $this->stateFilter))->orderBy('id')->paginate(50);
        $backgroundItems = $run?->items()->where('kind', 'model_background')->orderBy('id')->paginate(50, ['*'], 'backgroundPage');
        $products = $this->isEditing && $batch ? app(CatalogProcessor::class)->products($batch)->with('colors')->orderBy('model_code')->get() : collect();
        $validation = $batch?->runs()->where('operation', 'validation')->latest('id')->first();
        $sourcesAvailable = $batch && is_file(app(CatalogFiles::class)->path($batch->pdf_path));

        return compact('batch', 'runs', 'run', 'items', 'products', 'validation', 'sourcesAvailable', 'backgroundItems') + [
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
            'unchanged' => 'Változatlan', 'blocked' => 'Ütközés / hibás cél', 'diagnostic' => 'Csak ellenőrzés'][$state] ?? $state;
    }
}
