<?php

namespace App\Filament\Support\Actions;

use App\Models\AdminColumnPreset;
use App\Services\Admin\ColumnPresetService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;

class ColumnPresetActions
{
    public const NAMES = ['loadColumnPreset', 'saveColumnPreset', 'updateColumnPreset', 'deleteColumnPreset'];

    public static function make(Table $table): ActionGroup
    {
        $service = app(ColumnPresetService::class);
        $name = fn () => TextInput::make('name')->label('Név')->required()->maxLength(100);
        $notes = fn () => Textarea::make('notes')->label('Megjegyzés')->maxLength(1000)->rows(3);
        $selector = fn (bool $ownOnly) => Select::make('preset_id')->label('Mentett oszlopnézet')->required()
            ->searchable()->preload()->live()
            ->options(fn (): array => $service->presets($table, $ownOnly)->with('user:id,name')->orderBy('name')->get()
                ->groupBy(fn (AdminColumnPreset $preset): string => $preset->user_id === auth()->id() ? 'Saját nézetek' : 'Mások nézetei')
                ->map(fn ($presets) => $presets->mapWithKeys(fn (AdminColumnPreset $preset) => [$preset->id => $preset->name.($preset->user_id === auth()->id() ? '' : ' — '.$preset->user->name)])->all())->all());

        return ActionGroup::make([
            Action::make('loadColumnPreset')->label('Oszlopnézet betöltése')->icon('heroicon-o-folder-open')
                ->authorize(fn () => $service->canUse($table))
                ->modalDescription('Saját és más felhasználók nézetei is betölthetők. A szűrés és a kijelölt sorok nem változnak.')
                ->schema([
                    $selector(false)->afterStateUpdated(function ($state, Set $set) use ($service, $table): void {
                        $set('preview_notes', filled($state) ? $service->find($table, (int) $state)->notes : null);
                    }),
                    Textarea::make('preview_notes')->label('Megjegyzés')->disabled()->dehydrated(false)->rows(3),
                ])
                ->modalSubmitActionLabel('Betöltés')->modalCancelActionLabel('Mégse')
                ->action(function (array $data, Action $action) use ($service, $table): void {
                    self::validate($action, fn () => $service->apply($table, (int) $data['preset_id']));
                    Notification::make()->title('Oszlopnézet betöltve')->success()->send();
                }),
            Action::make('saveColumnPreset')->label('Aktuális nézet mentése új néven')->icon('heroicon-o-bookmark')
                ->authorize(fn () => $service->canUse($table))
                ->modalDescription('A jelenleg alkalmazott oszlopok, sorrendjük, valamint ahol támogatott, szélességük és tizedesbeállításuk kerül a saját mentéseid közé. Más nézetét is elmentheted így saját példányként.')
                ->schema([$name(), $notes()])->fillForm(['name' => '', 'notes' => null])
                ->modalSubmitActionLabel('Mentés új néven')->modalCancelActionLabel('Mégse')
                ->action(function (array $data, Action $action) use ($service, $table): void {
                    self::validate($action, fn () => $service->save($table, $data));
                    Notification::make()->title('Saját oszlopnézet elmentve')->success()->send();
                }),
            Action::make('updateColumnPreset')->label('Saját nézet felülírása / átnevezése')->icon('heroicon-o-pencil-square')
                ->authorize(fn () => $service->canUse($table))
                ->modalDescription('A kiválasztott saját nézet oszlopbeállításait felülírjuk a jelenleg alkalmazott beállításokkal. A neve és megjegyzése is módosítható. Más felhasználó mentését nem változtatjuk.')
                ->schema([
                    $selector(true)->afterStateUpdated(function ($state, Set $set) use ($service, $table): void {
                        $preset = filled($state) ? $service->find($table, (int) $state, true) : null;
                        $set('name', $preset?->name);
                        $set('notes', $preset?->notes);
                    }), $name(), $notes(),
                ])
                ->modalSubmitActionLabel('Saját nézet felülírása')->modalCancelActionLabel('Mégse')
                ->action(function (array $data, Action $action) use ($service, $table): void {
                    self::validate($action, fn () => $service->save($table, $data, (int) $data['preset_id']));
                    Notification::make()->title('Saját oszlopnézet frissítve')->success()->send();
                }),
            Action::make('deleteColumnPreset')->label('Saját nézet törlése')->icon('heroicon-o-trash')->color('danger')
                ->authorize(fn () => $service->canUse($table))->requiresConfirmation()
                ->modalDescription('Csak a kiválasztott saját mentést töröljük. Az aktuális lista és mások mentései megmaradnak.')
                ->schema([$selector(true)])->modalSubmitActionLabel('Saját nézet törlése')->modalCancelActionLabel('Mégse')
                ->action(function (array $data) use ($service, $table): void {
                    $service->delete($table, (int) $data['preset_id']);
                    Notification::make()->title('Saját oszlopnézet törölve')->success()->send();
                }),
        ])->label('Oszlopnézetek')->icon('heroicon-o-rectangle-group')->button()->color('gray')->dropdownWidth('md')
            ->visible(fn () => $service->canUse($table));
    }

    private static function validate(Action $action, callable $operation): void
    {
        try {
            $operation();
        } catch (ValidationException $exception) {
            $page = $action->getLivewire();
            $path = $page->getSchema($page->getMountedActionSchemaName())->getStatePath();
            throw ValidationException::withMessages(collect($exception->errors())
                ->mapWithKeys(fn ($messages, $field) => [$path.'.'.$field => $messages])->all());
        }
    }
}
