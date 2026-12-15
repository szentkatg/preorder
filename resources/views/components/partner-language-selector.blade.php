<div x-data data-partner-language-tools @partner-interface-language-changed.window="document.documentElement.lang = $event.detail.locale">
    <div class="flex flex-wrap items-center gap-2">
        <x-partner-language-picker :languages="$this->interfaceLanguages" :selected-id="$this->interfaceLanguageId" model="interfaceLanguageId" />
        <x-partner-help-link />
    </div>
    @error('interfaceLanguageId') <p role="alert" class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
</div>
