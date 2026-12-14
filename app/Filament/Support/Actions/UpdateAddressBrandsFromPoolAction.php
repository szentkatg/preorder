<?php

namespace App\Filament\Support\Actions;

use App\Filament\Support\AdminResourceTable;
use App\Models\PartnerAddress;
use App\Models\PartnerPoolSyncState;
use App\Services\Imports\PartnerPoolAddressBrandUpdater;
use DomainException;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class UpdateAddressBrandsFromPoolAction
{
    public static function make(): BulkAction
    {
        return BulkAction::make('updateBrandsFromPool')->label('Rendelhető márkák frissítése')
            ->icon('heroicon-o-arrow-path')->authorize(fn () => Gate::allows('View:ErpPartnerPool')
                && Gate::allows('Import:PartnerPool') && Gate::allows('viewAny', PartnerAddress::class)
                && Gate::allows('update', new PartnerAddress))
            ->authorizeIndividualRecords(false)->requiresConfirmation()
            ->modalHeading('Kijelölt címek rendelhető márkáinak frissítése')
            ->modalDescription('Csak a kijelölt, már létező vevőcímek márkaengedélyei változnak, partner ERP-kód és címkód alapján. A meglévő márkákat a pool listájára cseréljük, nem hozzáadjuk. Üres lista, inaktív/nem vevői forrás vagy hiányzó helyi cím esetén a sort kihagyjuk. Ismeretlen vagy inaktív márkakódnál a teljes művelet leáll, mentés nélkül. Meglévő rendelést és más címadatot nem módosítunk.')
            ->modalSubmitActionLabel('Márkák frissítése')->modalCancelActionLabel('Mégse')
            ->fillForm(function ($livewire): array {
                $batch = (string) PartnerPoolSyncState::find(1)?->active_batch_id;

                return ['source_batch_id' => $batch, 'confirmed' => false,
                    'selection_token' => PartnerPoolAddressBrandUpdater::selectionToken(self::selectedIds(null, $livewire), $batch)];
            })
            ->schema([
                Hidden::make('source_batch_id')->required()->rules(['uuid']),
                Hidden::make('selection_token')->required()->rules(['string', 'size:64']),
                Checkbox::make('confirmed')->label('Jóváhagyom a kijelölt címek rendelhető márkáinak cseréjét a pool szerint.')->accepted()->required(),
            ])
            ->action(function (array $data, $records, BulkAction $action, $livewire): void {
                try {
                    $result = app(PartnerPoolAddressBrandUpdater::class)->update(self::selectedIds($records, $livewire),
                        $data['source_batch_id'], $data['selection_token']);
                } catch (DomainException|ValidationException $exception) {
                    Notification::make()->danger()->title('A rendelhető márkák nem frissíthetők')->body($exception->getMessage())->send();
                    $action->halt();

                    return;
                }
                $skipped = $result['missing_address'] + $result['empty_source'] + $result['inactive_source'];
                $notice = Notification::make()->title('Rendelhető márkák frissítése kész')
                    ->body('Kijelölt sor: '.$result['selected'].'. Frissítve: '.$result['updated'].', változatlan: '.$result['unchanged']
                        .', nincs a címtörzsben: '.$result['missing_address'].', üres márkalista: '.$result['empty_source']
                        .', inaktív/nem vevői forrás: '.$result['inactive_source'].'.');
                $skipped ? $notice->warning() : $notice->success();
                $notice->send();
                $livewire->deselectAllTableRecords();
                AdminResourceTable::refreshPreservingState($livewire);
            });
    }

    private static function selectedIds($records, $livewire): array
    {
        return $livewire->isTrackingDeselectedTableRecords
            ? ($records ?? $livewire->getSelectedTableRecords())->modelKeys() : $livewire->selectedTableRecords;
    }
}
