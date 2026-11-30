<?php

namespace App\Filament\Pages;

use App\Models\Catalog;
use App\Models\CatalogProcessingBatch;
use App\Models\CatalogProcessingRun;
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
    }

    public function updatedRunId(): void
    {
        $this->selected = [];
        $this->stateFilter = '';
        $this->isEditing = false;
        $this->resetPage();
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
    }

    public function selectAll(): void
    {
        $this->selected = $this->run()->items()->when($this->stateFilter !== '', fn ($q) => $q->where('state', $this->stateFilter))
            ->whereIn('state', ['proposed', 'review'])->pluck('id')->map(fn ($id) => (string) $id)->all();
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    public function editItem(int $id): void
    {
        $run = $this->run();
        abort_unless($run->status === 'ready', 409);
        $item = $run->items()->findOrFail($id);
        abort_unless(in_array($item->kind, ['photos', 'metadata'], true), 422);
        $this->editingId = $id;
        $this->edit = $item->proposal;
        $this->isEditing = true;
    }

    public function saveItem(): void
    {
        $item = $this->run()->items()->findOrFail($this->editingId);
        app(CatalogProcessor::class)->editItem(auth('web')->user(), $item, $this->edit);
        $this->isEditing = false;
        $this->editingId = null;
        Notification::make()->success()->title('Javaslat mentve – a törzs még nem változott')->send();
    }

    public function applyAction(): Action
    {
        return Action::make('apply')->label('Kijelölt változások alkalmazása')->color('success')
            ->visible(fn () => auth('web')->user()?->can('Apply:Catalog'))
            ->disabled(fn () => ! $this->selected || ! $this->runId || $this->run()->status !== 'ready')
            ->requiresConfirmation()->modalHeading('Alkalmazzuk a kijelölt változásokat?')
            ->modalDescription('Csak a kijelölt javaslatok érvényesülnek. A fotóátnevezés nem írja át a képhivatkozásokat; ahhoz a 4. műveletet is el kell végezni. A partneroldali láthatóság nem változik.')
            ->action(function (): void {
                app(CatalogProcessor::class)->requestApply(auth('web')->user(), $this->run(), $this->selected);
                $this->selected = [];
                Notification::make()->success()->title('Alkalmazás háttérben elindítva')->send();
            });
    }

    public function rollbackAction(): Action
    {
        return Action::make('rollback')->label('Futás visszavonása')->color('danger')
            ->visible(fn () => auth('web')->user()?->can('Apply:Catalog') && $this->runId && $this->run()->status === 'applied')
            ->requiresConfirmation()->modalDescription('Csak akkor állítjuk vissza a régi értékeket, ha azóta nem változtak. A verziózott fájlok megmaradnak.')
            ->action(function (): void {
                app(CatalogProcessor::class)->rollback(auth('web')->user(), $this->run());
                Notification::make()->success()->title('A futás módosításai visszaállítva')->send();
            });
    }

    protected function getViewData(): array
    {
        $this->authorizeProcessing();
        $batch = $this->batchId ? CatalogProcessingBatch::with('catalog')->findOrFail($this->batchId) : null;
        $runs = $batch?->runs()->latest('id')->get() ?? collect();
        $run = $this->runId ? $this->run() : null;
        $items = $run?->items()->when($this->stateFilter !== '', fn ($q) => $q->where('state', $this->stateFilter))->orderBy('id')->paginate(50);
        $products = $this->isEditing && $batch ? app(CatalogProcessor::class)->products($batch)->with('colors')->orderBy('model_code')->get() : collect();

        return compact('batch', 'runs', 'run', 'items', 'products') + [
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
