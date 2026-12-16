<?php

namespace App\Services\Partner;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrderSummaryCacheVersion
{
    private const KEY = 'partner-order-summary:revision:v1';

    private const TABLES = ['orders', 'order_items', 'skus', 'item_assortments',
        'price_list_items', 'price_lists', 'exchange_rates', 'currencies',
        'partners', 'partner_addresses', 'brands', 'seasons', 'order_sheet_types',
        'order_types', 'translations', 'languages', 'products', 'colors'];

    private array $pending = [];

    private array $dirtyConnections = [];

    private int $localRevision = 0;

    private ?string $localToken = null;

    public function version(): string
    {
        $version = Cache::rememberForever(self::KEY, fn () => (string) Str::uuid());
        // A transaction must see its own writes, without sharing uncommitted totals.
        if (DB::connection()->transactionLevel() > 0 && isset($this->dirtyConnections[spl_object_id(DB::connection())])) {
            $version .= ':'.($this->localToken ??= (string) Str::uuid()).':'.$this->localRevision;
        }

        return $version;
    }

    public function queryExecuted(QueryExecuted $event): void
    {
        // Query events also cover mass updates/upserts and query-builder imports.
        // Cache/session writes do not match these tables, so there is no recursion.
        if (! preg_match('/^\s*(?:insert(?:\s+(?:ignore|or\s+replace))?\s+into|replace\s+into|update|delete\s+from|truncate(?:\s+table)?)\s+[`"]?([a-z0-9_]+)/i', $event->sql, $match)
            || ! in_array(strtolower($match[1]), self::TABLES, true)) {
            return;
        }

        $connection = $event->connection;
        $level = $connection->transactionLevel();
        if ($level === 0) {
            $this->invalidate();

            return;
        }

        $this->localRevision++;
        $connectionId = spl_object_id($connection);
        $this->dirtyConnections[$connectionId] = true;
        $key = $connectionId.':'.$level;
        if (isset($this->pending[$key])) {
            return;
        }
        $this->pending[$key] = true;
        // Rotate AFTER commit: another request may cache the old committed data
        // during an import. Invalidating only before the transaction is unsafe.
        $connection->afterCommit(function () use ($key, $connectionId): void {
            unset($this->pending[$key]);
            unset($this->dirtyConnections[$connectionId]);
            $this->invalidate();
        });
    }

    public function rolledBack(TransactionRolledBack $event): void
    {
        $prefix = spl_object_id($event->connection).':';
        if ($event->connection->transactionLevel() === 0) {
            unset($this->dirtyConnections[spl_object_id($event->connection)]);
        }
        foreach (array_keys($this->pending) as $key) {
            if (str_starts_with($key, $prefix) && (int) substr($key, strlen($prefix)) > $event->connection->transactionLevel()) {
                unset($this->pending[$key]);
            }
        }
        $this->localRevision++;
    }

    private function invalidate(): void
    {
        Cache::forever(self::KEY, (string) Str::uuid());
    }
}
