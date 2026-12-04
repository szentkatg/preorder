<?php

namespace App\Filament\Support\Concerns;

use Filament\Actions\Action;

trait HasHufRetailClipboardImport
{
    use HasRetailClipboardImport;

    public function importHufRetailClipboardAction(): Action
    {
        return $this->makeRetailClipboardImportAction(false);
    }

    public function hufRetailClipboardResultAction(): Action
    {
        return $this->makeRetailClipboardResultAction(false);
    }
}
