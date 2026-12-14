<?php

namespace App\Console\Commands;

use App\Services\Orders\OrderReferenceNumbers;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class OrderReferencePlan extends Command
{
    protected $signature = 'orders:reference-plan {--applied : Show the saved conversion ledger} {--json : Output JSON}';

    protected $description = 'Read-only preview of order reference conversion, or its saved old/new mapping';

    public function handle(OrderReferenceNumbers $numbers): int
    {
        $changes = $this->option('applied')
            ? DB::table('order_reference_changes')->orderBy('order_id')->get()->map(fn ($row) => (array) $row)->all()
            : $numbers->conversionPlan()['changes'];
        if ($this->option('json')) {
            $this->line(json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } else {
            $this->table(['Order ID', 'Partner ID', 'Old reference', 'New reference'], $changes);
            $this->info(count($changes).' references. Read-only; no data was changed.');
        }

        return self::SUCCESS;
    }
}
