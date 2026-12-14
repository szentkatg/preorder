<?php

use App\Services\Orders\OrderReferenceNumbers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Validate every code/capacity before DDL. Re-running after a MySQL DDL
        // interruption retains the conversion ledger and already assigned numbers.
        $plan = app(OrderReferenceNumbers::class)->conversionPlan();
        if (! Schema::hasTable('order_reference_counters')) {
            Schema::create('order_reference_counters', function (Blueprint $table): void {
                $table->string('prefix', 7)->primary();
                $table->unsignedSmallInteger('last_number')->default(0);
            });
        }
        if (! Schema::hasTable('order_reference_changes')) {
            Schema::create('order_reference_changes', function (Blueprint $table): void {
                $table->unsignedBigInteger('order_id')->primary();
                $table->unsignedBigInteger('partner_id');
                $table->string('old_reference', 100);
                $table->string('new_reference', 12)->unique();
            });
        }
        DB::transaction(function () use ($plan): void {
            foreach ($plan['changes'] as $change) {
                DB::table('order_reference_changes')->insert($change);
                $updated = DB::table('orders')->where('id', $change['order_id'])->where('reference_number', $change['old_reference'])
                    ->update(['reference_number' => $change['new_reference']]);
                if ($updated !== 1) {
                    throw new RuntimeException('An order changed during reference conversion; stop writes and retry.');
                }
            }
            foreach ($plan['counters'] as $prefix => $last) {
                DB::table('order_reference_counters')->updateOrInsert(['prefix' => $prefix], ['last_number' => $last]);
            }
        });
        $this->resizeReferenceColumn(12);
    }

    public function down(): void
    {
        $changes = DB::table('order_reference_changes')->get();
        foreach ($changes as $change) {
            $current = DB::table('orders')->where('id', $change->order_id)->value('reference_number');
            if ($current !== null && $current !== $change->new_reference) {
                throw new RuntimeException('An assigned reference changed; review before rollback.');
            }
        }
        $this->resizeReferenceColumn(100);
        DB::transaction(function () use ($changes): void {
            foreach ($changes as $change) {
                DB::table('orders')->where('id', $change->order_id)->where('reference_number', $change->new_reference)
                    ->update(['reference_number' => $change->old_reference]);
            }
        });
        Schema::drop('order_reference_changes');
        Schema::drop('order_reference_counters');
    }

    private function resizeReferenceColumn(int $length): void
    {
        // SQLite ignores VARCHAR lengths. Rebuilding the parent table merely to
        // change that ignored length can cascade-delete items inside a transaction.
        // MySQL/MariaDB enforce the length with ALTER TABLE, without a parent drop.
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        Schema::table('orders', function (Blueprint $table) use ($length): void {
            $table->string('reference_number', $length)->nullable()->change();
        });
    }
};
