<?php

namespace App\Models;

use App\Services\Orders\OrderReferenceNumbers;
use App\Services\Orders\OrderTotalsQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class Order extends Model
{
    public const STATUS_LOADED = 'loaded';

    protected static function booted(): void
    {
        static::saving(function (Order $order): void {
            if ($order->isDirty('reference_number') && mb_strlen((string) $order->reference_number) > OrderReferenceNumbers::MAX_LENGTH) {
                throw ValidationException::withMessages(['reference_number' => __('partner.reference_number_max')]);
            }
        });
        static::updating(function (Order $order): void {
            if ($order->getOriginal('status') === self::STATUS_LOADED && $order->isDirty('status') && $order->status !== self::STATUS_LOADED) {
                throw ValidationException::withMessages(['status' => __('partner.loaded_order_locked')]);
            }
        });
    }

    protected $fillable = [
        'season_id',
        'partner_id',
        'partner_address_id',
        'brand_id',
        'order_sheet_type_id',
        'reference_number',
        'order_type_id',
        'sordid',
        'price_list_id',
        'currency_id',
        'language_id',
        'status',
        'notes',
        'submitted_at',
    ];

    public function setReferenceNumberAttribute(mixed $value): void
    {
        $this->attributes['reference_number'] = is_string($value)
            ? trim($value)
            : $value;
    }

    public function season()
    {
        return $this->belongsTo(Season::class);
    }

    public function partner()
    {
        return $this->belongsTo(Partner::class);
    }

    public function partnerAddress()
    {
        return $this->belongsTo(PartnerAddress::class);
    }

    public function brand()
    {
        return $this->belongsTo(Brand::class);
    }

    public function orderSheetType()
    {
        return $this->belongsTo(OrderSheetType::class);
    }

    public function orderType()
    {
        return $this->belongsTo(OrderType::class);
    }

    public function priceList()
    {
        return $this->belongsTo(PriceList::class);
    }

    public function currency()
    {
        return $this->belongsTo(Currency::class);
    }

    public function language()
    {
        return $this->belongsTo(Language::class);
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function shareLinks()
    {
        return $this->hasMany(OrderShareLink::class);
    }

    public function getTotalOrderedUnitsAttribute(): int
    {
        if (array_key_exists('admin_total_ordered_units', $this->attributes)) {
            return (int) $this->attributes['admin_total_ordered_units'];
        }

        return $this->items->sum('quantity');
    }

    public function getTotalEffectiveQuantityAttribute(): int
    {
        if (array_key_exists('admin_total_effective_quantity', $this->attributes)) {
            return (int) $this->attributes['admin_total_effective_quantity'];
        }

        return $this->items->sum(fn ($item) => $item->effective_quantity);
    }

    public function getTotalValueAttribute(): float
    {
        if (array_key_exists('admin_total_value', $this->attributes)) {
            return (float) $this->attributes['admin_total_value'];
        }

        return $this->items->sum('line_total');
    }

    public function scopeWithAdminTotals(Builder $query): Builder
    {
        return OrderTotalsQuery::apply($query);
    }

    public function isSubmitted(): bool
    {
        // Loaded orders have passed submission and must retain the same edit/import lock.
        return in_array($this->status, ['submitted', self::STATUS_LOADED], true);
    }

    public function isLoaded(): bool
    {
        return $this->status === self::STATUS_LOADED;
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_LOADED => __('partner.status_loaded'),
            'submitted' => __('partner.status_submitted'),
            'draft' => __('partner.status_draft'),
            default => __('partner.status_in_progress'),
        };
    }
}
