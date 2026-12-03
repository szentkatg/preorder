<?php

namespace App\Services\Admin;

use App\Models\AdminColumnPreset;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ColumnPresetService
{
    public function canUse(Table $table): bool
    {
        $panel = Filament::getCurrentPanel();
        $user = auth()->user();
        if ($panel?->getId() !== 'admin' || ! $user instanceof User || ! $user->canAccessPanel($panel)) {
            return false;
        }
        $page = $table->getLivewire();
        if ($page instanceof ListRecords) {
            return $page::getResource()::canViewAny();
        }
        if ($page instanceof RelationManager) {
            return Gate::allows('view', $page->getOwnerRecord())
                && $page::canViewForRecord($page->getOwnerRecord(), $page->getPageClass());
        }

        return method_exists($page, 'canAccess') && $page::canAccess();
    }

    public function tableKey(Table $table): string
    {
        // Never include record IDs, search/filter state, currency or the acting user.
        return hash('sha256', $table->getLivewire()::class.'|'.$table->getQueryStringIdentifier());
    }

    public function presets(Table $table, bool $ownOnly = false): Builder
    {
        abort_unless($this->canUse($table), 403);

        return AdminColumnPreset::query()->where('table_key', $this->tableKey($table))
            ->when($ownOnly, fn (Builder $query) => $query->where('user_id', auth()->id()));
    }

    public function find(Table $table, int $id, bool $ownOnly = false): AdminColumnPreset
    {
        return $this->presets($table, $ownOnly)->findOrFail($id);
    }

    public function save(Table $table, array $data, ?int $id = null): AdminColumnPreset
    {
        abort_unless($this->canUse($table), 403);
        $preset = $id === null ? new AdminColumnPreset : $this->find($table, $id, true);
        $data['name'] = is_string($data['name'] ?? null) ? trim($data['name']) : $data['name'] ?? null;
        $data = Validator::make($data, ['name' => ['required', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000']])->validate();
        $nameKey = hash('sha256', mb_strtolower($data['name'], 'UTF-8'));
        if ($this->presets($table, true)->where('name_key', $nameKey)->when($id, fn (Builder $query) => $query->whereKeyNot($id))->exists()) {
            throw ValidationException::withMessages(['name' => 'Ezen a listán már van saját oszlopnézeted ezzel a névvel. Adj meg másik nevet, vagy válaszd a saját nézet felülírását.']);
        }
        $page = $table->getLivewire();
        $settings = ['version' => 1, 'columns' => $this->compact($this->normalize(
            $page->getDefaultTableColumnState(), $page->tableColumns, $table->hasReorderableColumns(),
        ))];
        if (method_exists($page, 'columnPresetExtras')) {
            $settings += $page->columnPresetExtras();
        }
        try {
            $preset->fill($data + ['user_id' => auth()->id(), 'table_key' => $this->tableKey($table),
                'name_key' => $nameKey, 'settings' => $settings])->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'Ezen a néven már létezik saját oszlopnézet. Adj meg másik nevet.']);
        }

        return $preset;
    }

    public function apply(Table $table, int $id): void
    {
        $preset = $this->find($table, $id);
        $settings = $preset->settings;
        if (($settings['version'] ?? null) !== 1 || ! is_array($settings['columns'] ?? null)) {
            throw ValidationException::withMessages(['preset_id' => 'Ez az oszlopnézet nem tölthető be.']);
        }
        $page = $table->getLivewire();
        $state = $this->normalize($page->getDefaultTableColumnState(), $settings['columns'], $table->hasReorderableColumns());
        DB::transaction(function () use ($page, $state, $settings): void {
            $page->applyTableColumnManager($state, true);
            if (method_exists($page, 'applyColumnPresetExtras')) {
                $page->applyColumnPresetExtras($settings);
            }
        });
        $page->flushCachedTableRecords();
    }

    public function delete(Table $table, int $id): void
    {
        $this->find($table, $id, true)->delete();
    }

    private function normalize(array $defaults, array $saved, bool $reorderable): array
    {
        $indexed = [];
        foreach ($saved as $item) {
            if (is_array($item) && is_string($item['type'] ?? null) && is_string($item['name'] ?? null)) {
                $indexed[$item['type'].'|'.$item['name']] ??= $item;
            }
        }
        $result = [];
        foreach ($defaults as $default) {
            $key = $default['type'].'|'.$default['name'];
            $item = $indexed[$key] ?? [];
            if ($default['type'] === 'group') {
                $default['columns'] = $this->normalize($default['columns'], is_array($item['columns'] ?? null) ? $item['columns'] : [], $reorderable);
            } elseif (($default['isToggleable'] ?? false) && is_bool($item['isToggled'] ?? null)) {
                $default['isToggled'] = $item['isToggled'];
            }
            // Metadata (visibility/permissions, labels, mandatory columns) always comes from the current table.
            $result[$key] = $default;
        }
        if ($reorderable) {
            $result = array_replace(array_intersect_key($indexed, $result), $result);
        }

        return array_values($result);
    }

    private function compact(array $columns): array
    {
        return array_map(fn (array $column): array => $column['type'] === 'group'
            ? ['type' => 'group', 'name' => $column['name'], 'columns' => $this->compact($column['columns'])]
            : ['type' => 'column', 'name' => $column['name'], 'isToggled' => (bool) $column['isToggled']], $columns);
    }
}
