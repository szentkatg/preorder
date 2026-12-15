@props(['languages', 'selectedId', 'model'])

@php
    $selectedCode = strtolower((string) data_get(collect($languages)->firstWhere('id', $selectedId), 'code', ''));
    $flagFile = match ($selectedCode) {
        'hu' => 'hu.svg',
        'en' => 'gb.svg',
        default => 'globe.svg',
    };
@endphp

<label class="flex items-center gap-2 whitespace-nowrap text-sm font-medium text-slate-700" data-partner-language-picker>
    <span>{{ __('partner.language') }}</span>
    <img
        data-partner-language-flag
        src="{{ asset('images/flags/'.$flagFile) }}"
        alt="" aria-hidden="true" width="24" height="16"
        class="block h-4 w-6 shrink-0 object-contain"
    >
    <select
        wire:model.live="{{ $model }}"
        wire:loading.attr="disabled"
        wire:target="{{ $model }}"
        aria-label="{{ __('partner.language') }}"
        class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-slate-900 shadow-sm"
    >
        @foreach ($languages as $language)
            <option value="{{ $language->id }}" @selected((string) $language->id === (string) $selectedId)>{{ strtoupper($language->code) }}</option>
        @endforeach
    </select>
</label>
