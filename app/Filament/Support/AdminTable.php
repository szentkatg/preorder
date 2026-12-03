<?php

namespace App\Filament\Support;

use App\Filament\Support\Actions\ColumnPresetActions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Tables\Table;

class AdminTable extends Table
{
    private ?ActionGroup $columnPresetActions = null;

    public function getToolbarActions(): array
    {
        $actions = parent::getToolbarActions();
        if ($this->supportsColumnPresets()) {
            $actions[] = $this->columnPresetActions();
        }

        return $actions;
    }

    public function getAction(string $name): ?Action
    {
        // Resolve on every Livewire request, not just during a previous render.
        if (in_array($name, ColumnPresetActions::NAMES, true) && $this->supportsColumnPresets()) {
            $this->columnPresetActions();
        }

        return parent::getAction($name);
    }

    private function supportsColumnPresets(): bool
    {
        return Filament::getCurrentPanel()?->getId() === 'admin'
            && ! $this->hasColumnsLayout()
            && ($this->hasToggleableColumns() || $this->hasReorderableColumns());
    }

    private function columnPresetActions(): ActionGroup
    {
        if ($this->columnPresetActions === null) {
            $this->columnPresetActions = ColumnPresetActions::make($this)->table($this);
        }
        foreach ($this->columnPresetActions->getFlatActions() as $action) {
            $this->cacheAction($action);
        }

        return $this->columnPresetActions;
    }
}
