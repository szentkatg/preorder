<div>
    @error('erpApi') <p role="alert" class="rounded bg-red-100 p-3 text-red-900">{{ $message }}</p> @enderror
    @if ($batch !== [])
        <div class="fixed inset-0 z-[100] flex items-center justify-center bg-black/50 p-4" data-erp-api-modal
            @if ($batch['running']) wire:poll.1s.keep-alive="process" @endif>
            <section role="dialog" aria-modal="true" aria-labelledby="erp-api-heading" class="max-h-[90vh] w-full max-w-3xl overflow-y-auto rounded-lg bg-white p-6 shadow-xl">
                <h2 id="erp-api-heading" class="text-lg font-semibold">{{ __($sheetOrderId !== null ? 'partner.erp_api_send_order' : 'partner.erp_api_send_selected') }}</h2>
                @if (! $batch['started'])
                    <p class="mt-3">{{ __('partner.erp_api_confirm', ['count' => count($batch['orders'])]) }}</p>
                    <p class="mt-2 text-sm text-gray-600">{{ __($sheetOrderId !== null ? 'partner.erp_api_sheet_price_hint' : 'partner.erp_api_price_hint') }}</p>
                    <form wire:submit="start" class="mt-4 space-y-4">
                        @if($sheetOrderId !== null)
                            <fieldset class="rounded border border-indigo-200 bg-indigo-50 p-3" data-erp-api-overrides>
                                <legend class="font-semibold">{{ __('partner.erp_api_override_heading') }}</legend>
                                <p class="mb-3 text-sm">{{ __('partner.erp_api_override_hint') }}</p>
                                <div class="grid gap-3 sm:grid-cols-3">
                                    <label>{{ __('partner.erp_api_partner_code') }}
                                        <input type="text" wire:model="overrides.partner_code" maxlength="11" required class="mt-1 w-full rounded border">
                                        @error('overrides.partner_code')<span role="alert" class="block text-sm text-red-700">{{ $message }}</span>@enderror
                                    </label>
                                    <label>{{ __('partner.address_code') }}
                                        <input type="text" wire:model="overrides.address_code" inputmode="numeric" maxlength="10" required class="mt-1 w-full rounded border">
                                        @error('overrides.address_code')<span role="alert" class="block text-sm text-red-700">{{ $message }}</span>@enderror
                                    </label>
                                    <label>{{ __('partner.order_type') }}
                                        <select wire:model="overrides.order_type" required class="mt-1 w-full rounded border">
                                            <option value="">{{ __('partner.erp_api_select_order_type') }}</option>
                                            @foreach($orderTypes as $type)<option value="{{ $type->code }}">{{ $type->code }} – {{ $type->translate('name') }}</option>@endforeach
                                        </select>
                                        @error('overrides.order_type')<span role="alert" class="block text-sm text-red-700">{{ $message }}</span>@enderror
                                    </label>
                                </div>
                                <label class="mt-3 block" for="erp-api-price-source">{{ __('partner.erp_api_price_source') }}
                                    <select id="erp-api-price-source" wire:model="priceSource" required class="mt-1 w-full rounded border" data-erp-api-price-source>
                                        <option value="order">{{ __('partner.erp_api_prices_order') }}</option>
                                        <option value="none">{{ __('partner.erp_api_prices_none') }}</option>
                                        <optgroup label="{{ __('partner.erp_api_price_lists') }}">
                                            @foreach($priceLists as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                                        </optgroup>
                                    </select>
                                </label>
                                <p class="mt-1 text-sm text-gray-600">{{ __('partner.erp_api_price_source_hint') }}</p>
                                @error('priceSource')<p role="alert" class="text-red-700">{{ $message }}</p>@enderror
                                @error('overrides')<p role="alert" class="text-red-700">{{ $message }}</p>@enderror
                            </fieldset>
                        @endif
                        <label class="block" for="erp-api-note">{{ __('partner.erp_export_note') }}
                            <textarea id="erp-api-note" wire:model="note" maxlength="250" rows="3" class="mt-1 w-full rounded border"></textarea>
                        </label>
                        @error('note') <p role="alert" class="text-red-700">{{ $message }}</p> @enderror
                        @if ($batch['resend_count'] > 0)
                            <div class="rounded bg-amber-100 p-3 text-amber-950">
                                <p>{{ __('partner.erp_api_resend_warning', ['count' => $batch['resend_count']]) }}</p>
                                <label class="mt-3 flex items-start gap-2"><input type="checkbox" wire:model="confirmResend" class="mt-1 rounded">{{ __('partner.erp_api_confirm_resend') }}</label>
                            </div>
                        @endif
                        <ul class="max-h-48 overflow-auto text-sm">
                            @foreach ($batch['orders'] as $entry)
                                <li>{{ $entry['reference'] }} @if ($entry['sordid']) — ERP: {{ $entry['sordid'] }} @endif</li>
                            @endforeach
                        </ul>
                        @error('erpApi') <p role="alert" class="text-red-700">{{ $message }}</p> @enderror
                        @error('erpApiNote') <p role="alert" class="text-red-700">{{ $message }}</p> @enderror
                        @error('erpExport') <p role="alert" class="text-red-700">{{ $message }}</p> @enderror
                        <div class="flex justify-end gap-3">
                            <button type="button" wire:click="close" wire:loading.attr="disabled" class="rounded border px-4 py-2">{{ __('partner.erp_export_cancel') }}</button>
                            <button type="submit" wire:loading.attr="disabled" class="rounded bg-indigo-700 px-4 py-2 text-white disabled:opacity-50">{{ __('partner.erp_api_start') }}</button>
                        </div>
                    </form>
                @else
                    <p role="status" class="mt-4">{{ __('partner.erp_api_progress', ['done' => $batch['position'], 'total' => count($batch['orders'])]) }}</p>
                    @if ($batch['running']) <p class="mt-2 text-sm">{{ __('partner.submit_multiple_keep_open') }}</p> @endif
                    <table class="mt-4 w-full text-left text-sm">
                        <thead><tr><th>{{ __('partner.reference_number') }}</th><th>{{ __('partner.status') }}</th><th>ERP sordid</th><th>{{ __('partner.erp_api_message') }}</th></tr></thead>
                        <tbody>
                        @foreach ($batch['results'] as $entry)
                            <tr class="border-t {{ $entry['status'] === 'success' ? 'text-green-800' : 'text-red-800' }}">
                                <td class="p-2">{{ $entry['reference'] }}</td><td class="p-2">{{ __('partner.erp_api_status_'.$entry['status']) }}</td>
                                <td class="p-2">{{ $entry['erp_sordid'] ?? '—' }}</td><td class="p-2">{{ $entry['message'] }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                    <div class="mt-4 flex justify-end"><button type="button" wire:click="close" @disabled($batch['running']) class="rounded border px-4 py-2 disabled:opacity-50">{{ __('partner.close') }}</button></div>
                @endif
            </section>
        </div>
    @endif
</div>
