<?php

namespace App\Services\Partner;

use App\Models\PartnerUser;
use App\Models\PriceList;
use Illuminate\Database\Eloquent\Builder;

class OrderSummaryPriceLists
{
    public function forUser(PartnerUser $user): Builder
    {
        $addresses = $user->accessibleAddressesQuery()->where('partner_addresses.active', true)
            ->whereHas('partner', fn (Builder $query) => $query->where('active', true));

        return PriceList::query()->where('active', true)->whereIn('type', ['wholesale', 'distributor'])
            ->whereHas('currency', fn (Builder $query) => $query->where('active', true))
            ->whereIn('id', $addresses->select('partner_addresses.price_list_id'))
            ->when(! $user->active, fn (Builder $query) => $query->whereRaw('1 = 0'));
    }
}
