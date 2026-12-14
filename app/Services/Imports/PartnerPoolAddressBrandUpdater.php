<?php

namespace App\Services\Imports;

use App\Models\Brand;
use App\Models\PartnerAddress;
use App\Models\PartnerPool;
use App\Models\PartnerPoolSyncState;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class PartnerPoolAddressBrandUpdater
{
    public static function selectionToken(array $ids, string $batch): string
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids, SORT_NUMERIC);

        return hash_hmac('sha256', 'pool-address-brands:'.auth()->id().':'.$batch.':'.implode(',', $ids), (string) config('app.key'));
    }

    public function update(array $ids, string $expectedBatch, string $token): array
    {
        Gate::authorize('View:ErpPartnerPool');
        Gate::authorize('Import:PartnerPool');
        Gate::authorize('viewAny', PartnerAddress::class);
        Gate::authorize('update', new PartnerAddress);
        Validator::make(['ids' => $ids, 'batch' => $expectedBatch], [
            'ids' => ['required', 'array', 'min:1'], 'ids.*' => ['required', 'integer', 'min:1'],
            'batch' => ['required', 'uuid'],
        ])->validate();
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (! hash_equals(self::selectionToken($ids, $expectedBatch), $token)) {
            throw new DomainException('A kijelölés megváltozott. Nyisd meg újra a műveletet; semmit sem módosítottunk.');
        }

        return DB::transaction(function () use ($ids, $expectedBatch): array {
            // Same lock as the publisher/importer: never mix pool snapshots.
            $state = PartnerPoolSyncState::lockForUpdate()->findOrFail(1);
            if ($state->active_batch_id !== $expectedBatch) {
                throw new DomainException('A partnerpool időközben frissült. Frissítsd a listát és jelölj ki újra; semmit sem módosítottunk.');
            }
            $rows = PartnerPool::where('batch_id', $expectedBatch)->whereKey($ids)->orderBy('id')->get();
            if ($rows->count() !== count($ids)) {
                throw new DomainException('Egy kijelölt poolsor már nem található. Semmit sem módosítottunk.');
            }
            $key = static fn ($value): string => Str::lower(trim((string) $value));
            $pairKey = static fn ($code, $addrid): string => json_encode([$key($code), $key($addrid)], JSON_THROW_ON_ERROR);
            $partnerCodes = $rows->pluck('erp_partner_code')->map($key)->unique()->values();
            $sourceCounts = PartnerPool::where('batch_id', $expectedBatch)
                ->whereIn(DB::raw('LOWER(TRIM(erp_partner_code))'), $partnerCodes)->get(['erp_partner_code', 'addrid'])
                ->countBy(fn ($row) => $pairKey($row->erp_partner_code, $row->addrid));
            $addresses = PartnerAddress::with(['partner', 'brands'])
                ->whereHas('partner', fn ($query) => $query->whereIn(DB::raw('LOWER(TRIM(erp_partner_code))'), $partnerCodes))
                ->whereIn(DB::raw('LOWER(TRIM(addrid))'), $rows->pluck('addrid')->map($key)->unique()->values())
                ->orderBy('id')->lockForUpdate()->get()
                ->groupBy(fn ($address) => $pairKey($address->partner?->erp_partner_code, $address->addrid));
            $brands = Brand::where('active', true)->get()->groupBy(fn ($brand) => $key($brand->code));
            $result = ['selected' => count($ids), 'updated' => 0, 'unchanged' => 0,
                'missing_address' => 0, 'empty_source' => 0, 'inactive_source' => 0];
            foreach ($rows as $row) {
                $pair = $pairKey($row->erp_partner_code, $row->addrid);
                if ($sourceCounts->get($pair, 0) !== 1) {
                    throw new DomainException('Több poolsor illeszkedik ugyanarra a partnerkód és címkód párra. Semmit sem módosítottunk.');
                }
                if (! $row->permits('customer') || ! $row->partner_active || ! $row->address_active) {
                    $result['inactive_source']++;

                    continue;
                }
                $matches = $key($row->erp_partner_code) !== '' && $key($row->addrid) !== ''
                    ? $addresses->get($pair, collect()) : collect();
                if ($matches->count() > 1) {
                    throw new DomainException('A kijelölt poolsorhoz több partnercím tartozik. Semmit sem módosítottunk.');
                }
                if ($matches->isEmpty()) {
                    $result['missing_address']++;

                    continue;
                }
                $address = $matches->first();
                Gate::authorize('update', $address);
                $codes = $row->brand_codes;
                if ($codes === null || $codes === []) {
                    $result['empty_source']++;

                    continue;
                }
                if (! is_array($codes) || ! array_is_list($codes)) {
                    throw new DomainException($address->name.': hibás márkatömb a poolban. Semmit sem módosítottunk.');
                }
                $newIds = [];
                foreach ($codes as $code) {
                    $matchingBrands = is_string($code) && $key($code) !== '' ? $brands->get($key($code), collect()) : collect();
                    if ($matchingBrands->count() !== 1) {
                        throw new DomainException($address->name.': ismeretlen, inaktív vagy nem egyértelmű márkakód a poolban. Semmit sem módosítottunk.');
                    }
                    $newIds[] = (int) $matchingBrands->first()->id;
                }
                $newIds = array_values(array_unique($newIds));
                sort($newIds);
                $oldIds = $address->brands->modelKeys();
                sort($oldIds);
                if ($oldIds === $newIds) {
                    $result['unchanged']++;

                    continue;
                }
                $address->brands()->sync($newIds);
                $result['updated']++;
            }

            return $result;
        }, 3);
    }
}
