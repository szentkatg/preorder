<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\Partner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class OrderReferenceNumbers
{
    public const MAX_LENGTH = 12;

    public function prefix(string $partnerCode): string
    {
        $code = mb_strtoupper(trim($partnerCode));
        // Short numeric partner codes use the usual P + six digits notation.
        if (preg_match('/^P([0-9]{1,6})$/D', $code, $match)) {
            $code = 'P'.str_pad($match[1], 6, '0', STR_PAD_LEFT);
        }
        $code = mb_substr($code, 0, 7);
        if (! preg_match('/^[A-Z0-9]{1,7}$/D', $code)) {
            throw ValidationException::withMessages(['reference_number' => __('partner.reference_partner_code_invalid')]);
        }

        return str_pad($code, 7, '0', STR_PAD_LEFT);
    }

    public function format(string $prefix, int $number): string
    {
        if ($number < 1 || $number > 999) {
            throw ValidationException::withMessages(['reference_number' => __('partner.reference_sequence_exhausted', ['code' => $prefix])]);
        }

        return 'PR'.$prefix.str_pad((string) $number, 3, '0', STR_PAD_LEFT);
    }

    private function highestUsed(string $prefix): int
    {
        $highest = (int) DB::table('order_reference_counters')->where('prefix', $prefix)->value('last_number');
        foreach (DB::table('orders')->where('reference_number', 'like', 'PR'.$prefix.'%')->pluck('reference_number') as $reference) {
            if (preg_match('/^PR'.preg_quote($prefix, '/').'([0-9]{3})$/Di', $reference, $match)) {
                $highest = max($highest, (int) $match[1]);
            }
        }

        return $highest;
    }

    public function suggest(Partner $partner): string
    {
        $prefix = $this->prefix($partner->erp_partner_code);

        return $this->format($prefix, $this->highestUsed($prefix) + 1);
    }

    public function create(array $attributes, bool $automatic = false): Order
    {
        return DB::transaction(function () use ($attributes, $automatic): Order {
            $partner = Partner::findOrFail($attributes['partner_id']);
            $reference = trim((string) ($attributes['reference_number'] ?? ''));
            $generated = preg_match('/^PR([A-Z0-9]{7})([0-9]{3})$/Di', $reference, $match);
            if ($automatic || $reference === '' || $generated) {
                $prefix = ($automatic || $reference === '') ? $this->prefix($partner->erp_partner_code) : strtoupper($match[1]);
                // The row is keyed by the seven-character code, not partner ID: truncated
                // codes share one locked counter and cannot produce duplicate references.
                DB::table('order_reference_counters')->insertOrIgnore(['prefix' => $prefix, 'last_number' => 0]);
                $counter = DB::table('order_reference_counters')->where('prefix', $prefix)->lockForUpdate()->first();
                // InnoDB REPEATABLE READ may already have an older snapshot from the
                // partner lookup. The locking read, not a later plain SELECT, is authoritative.
                $highest = max((int) $counter->last_number, $this->highestUsed($prefix));
                if ($automatic || $reference === '') {
                    $reference = $this->format($prefix, $highest + 1);
                } elseif (DB::table('orders')->whereRaw('LOWER(reference_number) = ?', [strtolower($reference)])->lockForUpdate()->first(['id'])) {
                    throw ValidationException::withMessages(['reference_number' => __('partner.reference_number_already_exists')]);
                }
                // Validate the serial even when the user typed a PR-style value.
                $this->format($prefix, (int) substr($reference, -3));
                DB::table('order_reference_counters')->where('prefix', $prefix)
                    ->update(['last_number' => max($highest, (int) substr($reference, -3))]);
            }
            $attributes['reference_number'] = $reference;

            return Order::create($attributes);
        }, 3);
    }

    /** Read-only, deterministic plan. Historical audit snapshots are not rewritten. */
    public function conversionPlan(): array
    {
        $orders = DB::table('orders')->leftJoin('partners', 'partners.id', '=', 'orders.partner_id')
            ->select('orders.id', 'orders.partner_id', 'orders.reference_number', 'partners.erp_partner_code')->orderBy('orders.id')->get();
        $counters = Schema::hasTable('order_reference_counters')
            ? DB::table('order_reference_counters')->pluck('last_number', 'prefix')->map(fn ($value) => (int) $value)->all() : [];
        foreach ($orders as $order) {
            if (preg_match('/^PR([A-Z0-9]{7})([0-9]{3})$/Di', (string) $order->reference_number, $match)) {
                $prefix = strtoupper($match[1]);
                $counters[$prefix] = max($counters[$prefix] ?? 0, (int) $match[2]);
            }
        }
        $changes = [];
        foreach ($orders as $order) {
            $old = (string) $order->reference_number;
            if (! preg_match('/^LEGACY-[0-9]+$/Di', trim($old)) && mb_strlen($old) <= self::MAX_LENGTH) {
                continue;
            }
            $prefix = $this->prefix((string) $order->erp_partner_code);
            $number = ($counters[$prefix] ?? 0) + 1;
            $changes[] = ['order_id' => $order->id, 'partner_id' => $order->partner_id,
                'old_reference' => $old, 'new_reference' => $this->format($prefix, $number)];
            $counters[$prefix] = $number;
        }

        return ['changes' => $changes, 'counters' => $counters];
    }
}
