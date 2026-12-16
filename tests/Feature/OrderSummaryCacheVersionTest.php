<?php

namespace Tests\Feature;

use App\Services\Partner\OrderSummaryCacheVersion;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OrderSummaryCacheVersionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->integer('quantity');
        });
        DB::table('orders')->insert(['id' => 1, 'quantity' => 1]);
    }

    public function test_bulk_writes_rotate_the_version_but_reads_and_unrelated_writes_do_not(): void
    {
        $cache = app(OrderSummaryCacheVersion::class);
        $original = $cache->version();
        DB::table('orders')->get();
        $this->assertSame($original, $cache->version());
        Schema::create('unrelated', fn (Blueprint $table) => $table->id());
        DB::table('unrelated')->insert(['id' => 1]);
        $this->assertSame($original, $cache->version());
        DB::table('orders')->upsert([['id' => 1, 'quantity' => 4]], ['id'], ['quantity']);
        $this->assertNotSame($original, $afterUpdate = $cache->version());
        DB::table('orders')->delete();
        $this->assertNotSame($afterUpdate, $cache->version());
    }

    public function test_transaction_writes_are_private_and_shared_revision_changes_only_after_commit(): void
    {
        $cache = app(OrderSummaryCacheVersion::class);
        $original = $cache->version();
        DB::beginTransaction();
        DB::table('orders')->update(['quantity' => 3]);
        $private = $cache->version();
        $this->assertNotSame($original, $private);
        // An independent request does not share the writer's dirty transaction state.
        $this->assertSame($original, (new OrderSummaryCacheVersion)->version());
        DB::table('orders')->update(['quantity' => 5]);
        $this->assertNotSame($private, $cache->version());
        DB::commit();
        $this->assertNotSame($original, $committed = $cache->version());
        $this->assertSame($committed, (new OrderSummaryCacheVersion)->version());
    }

    public function test_rollback_keeps_shared_totals_valid_and_does_not_leave_a_dirty_callback(): void
    {
        $cache = app(OrderSummaryCacheVersion::class);
        $original = $cache->version();
        DB::beginTransaction();
        DB::table('orders')->update(['quantity' => 7]);
        $this->assertNotSame($original, $cache->version());
        DB::rollBack();
        $this->assertSame(1, DB::table('orders')->value('quantity'));
        $this->assertSame($original, $cache->version());
        DB::transaction(fn () => DB::table('orders')->update(['quantity' => 8]));
        $this->assertNotSame($original, $cache->version());
    }

    public function test_nested_rollback_does_not_suppress_invalidation_of_later_writes(): void
    {
        $cache = app(OrderSummaryCacheVersion::class);
        $original = $cache->version();
        DB::beginTransaction();
        DB::beginTransaction();
        DB::table('orders')->update(['quantity' => 4]);
        DB::rollBack();
        DB::beginTransaction();
        DB::table('orders')->update(['quantity' => 9]);
        DB::commit();
        $this->assertSame($original, (new OrderSummaryCacheVersion)->version());
        DB::commit();
        $this->assertNotSame($original, $cache->version());
        $this->assertSame(9, DB::table('orders')->value('quantity'));
    }

    public function test_a_later_savepoint_rollback_cannot_hide_earlier_uncommitted_writes(): void
    {
        $cache = app(OrderSummaryCacheVersion::class);
        $original = $cache->version();
        DB::beginTransaction();
        DB::beginTransaction();
        DB::table('orders')->update(['quantity' => 3]);
        DB::commit();
        DB::beginTransaction();
        DB::table('orders')->update(['quantity' => 7]);
        DB::rollBack();
        $this->assertSame(3, DB::table('orders')->value('quantity'));
        $this->assertNotSame($original, $cache->version());
        DB::commit();
        $this->assertNotSame($original, (new OrderSummaryCacheVersion)->version());
    }
}
