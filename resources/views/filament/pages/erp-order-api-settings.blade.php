<x-filament-panels::page>
    <x-filament::section>
        <p class="mb-4 text-sm">A beküldést kizárólag aktív partneroldali képviselő használhatja, akinek az e-mail-címe az adminfelhasználók között is szerepel. A korábbi küldés utáni újraküldés külön megerősítést kér; időtúllépésnél előbb ellenőrizd az ERP-t.</p>
        {{ $this->form }}
        @error('settings') <p role="alert" class="mt-3 text-red-600">{{ $message }}</p> @enderror
    </x-filament::section>
    <x-filament::section heading="ERP API-küldések naplója">
        {{ $this->table }}
    </x-filament::section>
</x-filament-panels::page>
