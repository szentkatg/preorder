<?php

namespace App\Services\Imports;

use App\Models\Brand;
use App\Models\Currency;
use App\Models\Language;
use App\Models\OrderSheetType;
use App\Models\OrderType;
use App\Models\Partner;
use App\Models\PartnerAddress;
use App\Models\PartnerPool;
use App\Models\PartnerPoolSyncState;
use App\Models\PartnerUser;
use App\Models\PriceList;
use App\Models\Supplier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PartnerPoolImporter
{
    public function defaults(PartnerPool $row, string $type): array
    {
        $missing = [];
        $ids = function (string $model, array $codes, string $label) use (&$missing): array {
            $codes = collect($codes)->filter(fn ($code): bool => is_string($code) && trim($code) !== '')
                ->map(fn (string $code): string => trim($code))->unique(fn (string $code): string => Str::lower($code));
            if ($codes->isEmpty()) {
                return [];
            }
            $matches = $model::where('active', true)
                ->whereIn(DB::raw('LOWER(code)'), $codes->map(fn (string $code): string => Str::lower($code))->values()->all())
                ->get(['id', 'code'])->groupBy(fn ($record): string => Str::lower($record->code));
            $result = [];
            foreach ($codes as $code) {
                $options = $matches->get(Str::lower($code));
                if ($options?->count() === 1) {
                    $result[] = $options->first()->id;
                } else {
                    $missing[] = $label.': '.$code;
                }
            }

            return $result;
        };
        $priceLists = $ids(PriceList::class, filled($row->price_list_code) ? [$row->price_list_code] : [], 'Árlista');
        $currencies = $ids(Currency::class, filled($row->currency_code) ? [$row->currency_code] : [], 'Pénznem');
        $languages = $ids(Language::class, filled($row->language_code) ? [$row->language_code] : [], 'Nyelv');
        $brands = $ids(Brand::class, $row->brand_codes ?? [], 'Márka');
        $sheets = $ids(OrderSheetType::class, $row->order_sheet_type_codes ?? [], 'Rendelőlaptípus');
        $types = $ids(OrderType::class, $row->order_type_codes ?? [], 'Rendeléstípus');

        return [
            'target_type' => $type,
            'country' => preg_match('/^[A-Za-z]{2}$/D', (string) $row->country) ? strtoupper($row->country) : null,
            'price_list_id' => $priceLists[0] ?? null,
            'currency_id' => $currencies[0] ?? null,
            'language_id' => $languages[0] ?? null,
            'brand_ids' => $brands, 'order_sheet_type_ids' => $sheets, 'order_type_ids' => $types, 'allow_assortment_ordering' => false,
            'new_user_email' => trim((string) $row->partner_email), 'new_user_name' => trim((string) $row->contact_name),
            'attach_existing_user' => false,
            'suggestion_notice' => $missing === [] ? null : 'Nem párosítható (hiányzó, inaktív vagy nem egyértelmű) ERP-javaslatok: '
                .implode('; ', $missing).'. Válaszd ki a megfelelő törzsadatokat kézzel.',
        ];
    }

    public function import(int $rowId, string $expectedBatch, array $input): array
    {
        Gate::authorize('View:ErpPartnerPool');
        Gate::authorize('Import:PartnerPool');

        return DB::transaction(function () use ($rowId, $expectedBatch, $input): array {
            // The Python publisher locks this same singleton: a refresh cannot
            // replace the selected snapshot halfway through an import.
            $state = PartnerPoolSyncState::lockForUpdate()->findOrFail(1);
            if ($state->active_batch_id !== $expectedBatch) {
                throw ValidationException::withMessages(['target_type' => 'A partnerpool időközben frissült. Zárd be az ablakot, frissítsd a listát és válassz újra.']);
            }
            $row = PartnerPool::where('batch_id', $expectedBatch)->findOrFail($rowId);
            $type = Validator::make($input, ['target_type' => ['required', Rule::in(['customer', 'supplier', 'both'])]])->validate()['target_type'];
            foreach ($type === 'both' ? ['customer', 'supplier'] : [$type] as $destination) {
                if (! $row->permits($destination)) {
                    throw ValidationException::withMessages(['target_type' => 'Az ERP-beli partnertípus ezt az átvételt nem engedélyezi.']);
                }
            }
            if (! $row->partner_active || ($row->addrid !== null && ! $row->address_active)) {
                throw ValidationException::withMessages(['target_type' => 'Inaktív ERP-partner vagy cím nem vehető át.']);
            }
            $customer = in_array($type, ['customer', 'both'], true);
            $supplier = in_array($type, ['supplier', 'both'], true);
            if ($customer) {
                Gate::authorize('create', Partner::class);
                Gate::authorize('create', PartnerAddress::class);
            }
            if ($supplier) {
                Gate::authorize('create', Supplier::class);
            }
            $rules = ['country' => ['required', 'regex:/^[A-Za-z]{2}$/D']];
            if ($customer) {
                $rules += [
                    'price_list_id' => ['required', 'integer', Rule::exists('price_lists', 'id')->where('active', true)],
                    'currency_id' => ['required', 'integer', Rule::exists('currencies', 'id')->where('active', true)],
                    'language_id' => ['required', 'integer', Rule::exists('languages', 'id')->where('active', true)],
                    'brand_ids' => ['required', 'array', 'min:1'], 'brand_ids.*' => ['integer', 'distinct', Rule::exists('brands', 'id')->where('active', true)],
                    'order_sheet_type_ids' => ['required', 'array', 'min:1'], 'order_sheet_type_ids.*' => ['integer', 'distinct', Rule::exists('order_sheet_types', 'id')->where('active', true)],
                    'order_type_ids' => ['present', 'array'], 'order_type_ids.*' => ['integer', 'distinct', Rule::exists('order_types', 'id')->where('active', true)],
                    'allow_assortment_ordering' => ['required', 'boolean'],
                ];
            }
            $data = Validator::make($input, $rules)->validate();
            $sourceRules = [
                'erp_partner_code' => ['required', 'string', 'max:50'], 'partner_name' => ['required', 'string', 'max:255'],
                'short_name' => ['nullable', 'string', 'max:255'],
                'addrid' => [$customer ? 'required' : 'nullable', 'string', 'max:100'],
            ];
            if ($customer) {
                $sourceRules += [
                    'partner_email' => ['nullable', 'string', 'max:255'], 'partner_phone' => ['nullable', 'string', 'max:255'],
                    'sales_rep_erp_partner_code' => ['nullable', 'string', 'max:50'],
                    'address_name' => ['required', 'string', 'max:255'],
                    'street' => ['nullable', 'string', 'max:255'], 'address_email' => ['nullable', 'string', 'max:255'],
                ];
            }
            Validator::make($row->getAttributes(), $sourceRules)->validate();
            if ($customer && (int) PriceList::findOrFail($data['price_list_id'])->currency_id !== (int) $data['currency_id']) {
                throw ValidationException::withMessages(['currency_id' => 'Az árlista és a cím pénzneme egyezzen meg.']);
            }

            $created = [];
            $partner = $address = $vendor = $partnerUser = null;
            if ($customer) {
                $partner = Partner::where('erp_partner_code', $row->erp_partner_code)->lockForUpdate()->first();
                if (! $partner) {
                    $partner = Partner::create(['erp_partner_code' => $row->erp_partner_code, 'name' => $row->partner_name,
                        'email' => $row->partner_email, 'phone' => $row->partner_phone,
                        'sales_rep_erp_partner_code' => $row->sales_rep_erp_partner_code, 'active' => true]);
                    $created[] = 'partner';
                }
                // Do not reuse the legacy importer's addrid-only lookup: a
                // matching address owned by a different partner is never moved.
                $address = PartnerAddress::where('partner_id', $partner->id)->where('addrid', $row->addrid)->lockForUpdate()->first();
                if (! $address) {
                    if (PartnerAddress::where('addrid', $row->addrid)->exists()) {
                        throw ValidationException::withMessages(['target_type' => 'Ez a címkód már másik partnerhez tartozik. Az átvétel nem helyezhet át meglévő címet.']);
                    }
                    $address = PartnerAddress::create(['partner_id' => $partner->id, 'addrid' => $row->addrid,
                        'name' => $row->address_name, 'country' => strtoupper($data['country']), 'zip' => $row->zip,
                        'city' => $row->city, 'street' => $row->street, 'contact_name' => $row->contact_name,
                        'email' => $row->address_email, 'phone' => $row->address_phone,
                        'price_list_id' => $data['price_list_id'], 'currency_id' => $data['currency_id'],
                        'language_id' => $data['language_id'], 'allow_assortment_ordering' => $data['allow_assortment_ordering'], 'active' => true]);
                    $address->brands()->sync($data['brand_ids']);
                    $address->orderSheetTypes()->sync($data['order_sheet_type_ids']);
                    $address->orderTypes()->sync($data['order_type_ids']);
                    $created[] = 'address';
                }
                $account = $this->provisionPartnerUser($partner, $address, $row, $input);
                $partnerUser = $account['user'];
                if ($account['created']) {
                    $created[] = 'partner_user';
                } elseif ($account['linked']) {
                    $created[] = 'partner_user_address:'.$partnerUser->id;
                }
            }
            if ($supplier) {
                $vendor = Supplier::where('erp_partner_code', $row->erp_partner_code)->lockForUpdate()->first();
                if (! $vendor) {
                    $vendor = Supplier::create(['erp_partner_code' => $row->erp_partner_code, 'name' => $row->partner_name,
                        'short_name' => $row->short_name, 'addrid' => $row->addrid, 'country_code' => strtoupper($data['country']), 'active' => true]);
                    $created[] = 'supplier';
                }
            }
            DB::table('partnerpool_import_logs')->insert(['user_id' => auth()->id(), 'source_batch_id' => $expectedBatch,
                'source_row_key' => $row->row_key, 'erp_partner_code' => $row->erp_partner_code, 'addrid' => $row->addrid,
                'target_type' => $type, 'partner_id' => $partner?->id, 'partner_address_id' => $address?->id,
                'supplier_id' => $vendor?->getKey(), 'created_records' => json_encode($created, JSON_THROW_ON_ERROR), 'created_at' => now()]);

            return ['created' => $created, 'partner_id' => $partner?->id, 'address_id' => $address?->id,
                'supplier_id' => $vendor?->getKey(), 'partner_user_id' => $partnerUser?->id,
                'partner_user_created' => isset($account) && $account['created'],
                'partner_user_linked' => isset($account) && $account['linked'], 'partner_user_active' => $partnerUser?->active];
        }, 3);
    }

    private function provisionPartnerUser(Partner $partner, PartnerAddress $address, PartnerPool $row, array $input): array
    {
        // An inactive account still counts. Never bypass a disabled account or reset
        // an existing user's password, role, identity or address assignments.
        if ($partner->users()->lockForUpdate()->first() || $address->additionalUsers()->lockForUpdate()->first()) {
            return ['user' => null, 'created' => false, 'linked' => false];
        }
        $email = array_key_exists('new_user_email', $input) ? $input['new_user_email'] : $row->partner_email;
        $name = array_key_exists('new_user_name', $input) ? $input['new_user_name'] : $row->contact_name;
        $email = is_string($email) ? Str::lower(trim($email)) : $email;
        $name = is_string($name) ? trim($name) : $name;
        Validator::make(['new_user_email' => $email, 'attach_existing_user' => $input['attach_existing_user'] ?? false], [
            'new_user_email' => ['required', 'string', 'email:rfc', 'max:255'], 'attach_existing_user' => ['required', 'boolean'],
        ], ['new_user_email.required' => 'Add meg az új vagy csatolandó felhasználó e-mail címét.',
            'new_user_email.email' => 'Érvényes e-mail címet adj meg; az adat itt helyben javítható.'])->validate();
        $existing = PartnerUser::whereRaw('LOWER(TRIM(email)) = ?', [$email])->lockForUpdate()->first();
        if ($existing) {
            if (! ($input['attach_existing_user'] ?? false)) {
                throw ValidationException::withMessages(['new_user_email' => 'Ezzel az e-mail címmel már létezik felhasználó. Javítsd a címet, vagy jelöld be a meglévő fiók csatolását. Az átvétel nem történt meg.']);
            }
            Gate::authorize('update', $existing);
            $links = $existing->additionalAddresses()->syncWithoutDetaching([$address->id]);

            return ['user' => $existing, 'created' => false, 'linked' => $links['attached'] !== []];
        }
        Gate::authorize('create', PartnerUser::class);
        Validator::make(['new_user_name' => $name], ['new_user_name' => ['required', 'string', 'max:255']],
            ['new_user_name.required' => 'Add meg az új felhasználó nevét; a kapcsolattartó itt helyben pótolható.'])->validate();
        try {
            $user = PartnerUser::create(['partner_id' => $partner->id, 'role' => PartnerUser::ROLE_PARTNER_ADMIN,
                'name' => $name, 'email' => $email, 'password' => 'aa11', 'active' => true]);

            return ['user' => $user, 'created' => true, 'linked' => false];
        } catch (UniqueConstraintViolationException $error) {
            // A concurrent manual account creation may win the email's unique key.
            throw ValidationException::withMessages(['new_user_email' => 'Az e-mail címmel időközben már létrejött egy felhasználó. Javítsd a címet, vagy válaszd a meglévő fiók csatolását; az átvétel nem történt meg.']);
        }
    }
}
