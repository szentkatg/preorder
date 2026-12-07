<?php

namespace App\Filament\Support\Concerns;

use App\Filament\Pages\PricingForeignRetailCalculations;
use App\Filament\Pages\PricingHufRetailCalculations;
use App\Models\PriceList;
use App\Models\PricingCalculationRow;
use App\Services\Pricing\ForeignRetailCalculator;
use App\Services\Pricing\RetailClipboardImportService;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Livewire\Partials\PartialsComponentHook;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;

trait HasRetailClipboardImport
{
    #[Locked]
    public array $hufRetailClipboardResult = [];

    #[Locked]
    public ?string $hufRetailClipboardResultId = null;

    #[Locked]
    public array $foreignRetailClipboardResult = [];

    #[Locked]
    public ?string $foreignRetailClipboardResultId = null;

    private function retailClipboardPrefix(bool $foreign): string
    {
        return $foreign ? 'foreignRetail' : 'hufRetail';
    }

    private function retailClipboardCurrency(bool $foreign): string
    {
        return $foreign ? $this->retailCurrencyCode() : 'HUF';
    }

    private function retailClipboardCacheKey(bool $foreign): string
    {
        $resultId = $this->{$this->retailClipboardPrefix($foreign).'ClipboardResultId'};

        return ($foreign ? 'foreign' : 'huf').'-retail-clipboard:'.auth()->id().':'.$this->getId().':'.$resultId;
    }

    protected function canImportRetailClipboard(bool $foreign): bool
    {
        return static::class === ($foreign ? PricingForeignRetailCalculations::class : PricingHufRetailCalculations::class)
            && (! $foreign || in_array($this->retailCurrencyCode(), ForeignRetailCalculator::CURRENCIES, true)) && static::canAccess()
            && $this->pricingWorkspaceIsEditable() && Gate::allows('update', new PricingCalculationRow);
    }

    protected function retailClipboardPriceListOptions(bool $foreign): array
    {
        $currency = $this->retailClipboardCurrency($foreign);

        return PriceList::query()->where('active', true)->where('type', 'retail')
            ->whereHas('currency', fn ($query) => $query->where('code', $currency))
            ->whereIn('id', PricingCalculationRow::query()->select('price_list_id')
                ->where('pricing_project_id', $this->pricingProjectId)->where('price_type', PricingCalculationRow::TYPE_RETAIL)
                ->whereHas('currency', fn ($query) => $query->where('code', $currency)))
            ->orderBy('code')->pluck('code', 'id')->all();
    }

    protected function makeRetailClipboardImportAction(bool $foreign): Action
    {
        $prefix = $this->retailClipboardPrefix($foreign);
        $currency = $this->retailClipboardCurrency($foreign);

        return Action::make($foreign ? 'importForeignRetailClipboard' : 'importHufRetailClipboard')->label('Manuális árak vágólapról')->icon('heroicon-o-clipboard-document-list')
            ->visible(fn () => $this->canImportRetailClipboard($foreign))->authorize(fn () => $this->canImportRetailClipboard($foreign))
            ->modalHeading(fn () => 'Manuális '.$this->retailClipboardCurrency($foreign).' kisker árak — '.$this->pricingSelectedProject?->name)
            ->modalWidth(Width::ThreeExtraLarge)->modalSubmitActionLabel('Árak betöltése')->modalCancelActionLabel('Mégse')
            ->modalDescription('Excelből másold ki a két oszlopot (modellkód, ár), majd Ctrl+V-vel illeszd be. Csak a kiválasztott árprojekt és árlista meglévő kalkulációit módosítjuk, a táblázat szűrésétől és lapozásától függetlenül. Több színszintű kalkulációnál a modell minden színsorát ellenőrizzük.')
            ->schema([
                Select::make('price_list_id')->label($currency.' kisker árlista')->required()
                    ->options(fn () => $this->retailClipboardPriceListOptions($foreign))
                    ->default(function () use ($foreign) {
                        $options = $this->retailClipboardPriceListOptions($foreign);

                        return count($options) === 1 ? array_key_first($options) : null;
                    })
                    ->helperText('Csak már kiszámított '.$currency.' kisker árlisták választhatók. Ha nincs ilyen, előbb futtasd az újraszámítást. Nincs pénznem-átváltás.'),
                Textarea::make('clipboard_data')->label('Modellkód és manuális ár')->required()->rows(10)
                    ->maxLength(RetailClipboardImportService::MAX_LENGTH)
                    ->placeholder($foreign ? "Modellkód\tÁr\nB10024-W27\t29,95\nB03028 W27\t34.95" : "Modellkód\tÁr\nB10024-W27\t12 990\nB03028 W27\t14990,50")
                    ->helperText('Legfeljebb 2000 adatsor; a fejléc nem kötelező. A modellkódból eltávolítjuk a szóközöket és kötőjeleket. Ha a beillesztett ár a kalkulált és a végleges árral is egyezik, a sor kimarad. Ha csak a kalkulálttal egyezik, a régi kézi/megtartott árat töröljük, így a kalkulált lesz a végleges, üres manuális mezővel. Egyébként felülírjuk a manuális árat. A módosított sorok új jóváhagyást igényelnek. A függő árakat felülvizsgálatra jelöljük; a publikált árak nem változnak.'),
            ])
            ->action(function (array $data, Action $action) use ($foreign, $prefix): void {
                abort_unless($this->canImportRetailClipboard($foreign), 403);
                $project = $this->pricingSelectedProject;
                $options = $this->retailClipboardPriceListOptions($foreign);
                abort_unless($project && isset($options[$data['price_list_id'] ?? '']), 422);
                try {
                    $result = app(RetailClipboardImportService::class)->import(
                        $project, PriceList::findOrFail($data['price_list_id']), $data['clipboard_data'], $this->retailClipboardCurrency($foreign),
                    );
                } catch (DomainException $exception) {
                    Notification::make()->danger()->title('A betöltés nem indítható')->body($exception->getMessage())->send();
                    $action->halt();

                    return;
                }
                if ($this->{$prefix.'ClipboardResultId'} !== null) {
                    Cache::forget($this->retailClipboardCacheKey($foreign));
                }
                $this->{$prefix.'ClipboardResultId'} = (string) Str::uuid();
                Cache::put($this->retailClipboardCacheKey($foreign), $result, now()->addHour());
                // Keep the full report out of every subsequent Livewire request's snapshot.
                $this->{$prefix.'ClipboardResult'} = collect($result)->except(['entries', 'row_ids'])->all();
                // Preserve row positions, column preferences and filters; update only affected cells and averages.
                $this->refreshPricingRows(rowIds: $result['row_ids']);
                $this->replaceMountedAction($prefix.'ClipboardResult');
                // Replacing a modal at the same nesting level does not queue a modal partial itself.
                app(PartialsComponentHook::class)->renderPartial($this, fn (): array => [
                    'action-modals' => view('filament-actions::components.modals'),
                ]);
            });
    }

    protected function makeRetailClipboardResultAction(bool $foreign): Action
    {
        $prefix = $this->retailClipboardPrefix($foreign);

        return Action::make($prefix.'ClipboardResult')->label('Vágólapos betöltés eredménye')
            ->authorize(fn () => static::class === ($foreign ? PricingForeignRetailCalculations::class : PricingHufRetailCalculations::class)
                && static::canAccess() && $this->{$prefix.'ClipboardResultId'} !== null)
            ->modalHeading('Vágólapos árbetöltés eredménye')->modalWidth(Width::SevenExtraLarge)
            ->modalSubmitAction(false)->modalCancelActionLabel('Bezárás')
            ->modalContent(fn () => view('filament.pricing.huf-retail-clipboard-result', [
                'result' => Cache::get($this->retailClipboardCacheKey($foreign), $this->{$prefix.'ClipboardResult'} + ['expired' => true]),
            ]));
    }
}
