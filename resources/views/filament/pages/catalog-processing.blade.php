<x-filament-panels::page>
    <style>
        .catalog-workbench{display:grid;gap:12px}.catalog-workbench label{font-size:13px}.catalog-workbench select,.catalog-workbench input:not([type=checkbox]){max-width:100%;border:1px solid #6b7280;border-radius:5px;padding:4px 8px;background:transparent}.catalog-toolbar{display:flex;gap:10px;align-items:center;flex-wrap:wrap}.catalog-box{border:1px solid #6b728060;border-radius:8px;padding:12px}.catalog-workbench table{width:100%;border-collapse:collapse;font-size:13px}.catalog-workbench td,.catalog-workbench th{border:1px solid #6b728050;padding:4px 7px;text-align:left;vertical-align:top}.catalog-workbench th{background:#6b728020}.catalog-thumb{width:96px;height:90px;object-fit:contain;background:white}.catalog-note{font-size:12px;opacity:.8}.catalog-warning{color:#dc2626}.catalog-edit{display:grid;grid-template-columns:170px minmax(150px,1fr);gap:8px;align-items:center}
    </style>
    <div class="catalog-workbench" @if($run && in_array($run->status, ['queued', 'running', 'applying'])) wire:poll.4s @endif>
        <details class="catalog-box" @if(!$batch) open @endif>
            <summary style="cursor:pointer;font-weight:600">Új PDF-verzió / új munkamenet feltöltése</summary>
            <form action="{{ route('admin.catalog-processing.upload') }}" method="POST" enctype="multipart/form-data" x-data="{count:0,busy:false}" x-on:submit="busy=true" style="display:grid;gap:10px;margin-top:12px">
                @csrf
                <label>Katalógus (szezon / márka / rendelőlaptípus)
                    <select name="catalog_id" required style="width:100%">
                        <option value="">Válasszon katalógust…</option>
                        @foreach($catalogs as $catalog)
                            <option value="{{ $catalog->id }}" @selected($batch?->catalog_id === $catalog->id)>{{ $catalog->season?->code }} / {{ $catalog->brand?->name }} / {{ $catalog->orderSheetType?->name }} – {{ $catalog->name }}</option>
                        @endforeach
                    </select>
                </label>
                <div class="catalog-toolbar">
                    <label>PDF-katalógus <input type="file" name="pdf" accept="application/pdf,.pdf" required></label>
                    <label>Termékfotók ZIP-ben (opcionális) <input type="file" name="archive" accept="application/zip,.zip"></label>
                    <label>Vagy képmappa (opcionális) <input type="file" name="photos[]" webkitdirectory multiple accept="image/jpeg,image/png,image/webp" x-on:change="count=$event.target.files.length"></label>
                    <input type="hidden" name="expected_photos" x-bind:value="count" value="0">
                </div>
                <p class="catalog-note">Sok képhez ZIP ajánlott: a mappás feltöltésre a PHP fájldarabszám-korlátja is érvényes. A PDF és ZIP külön-külön legfeljebb {{ (int) config('catalog-processing.max_upload_kb') / 1024 }} MB lehet, a szerver további korlátaitól függően. Új PDF-verzióhoz készítsen új munkamenetet; a régi párosítások és naplók megmaradnak.</p>
                <div><x-filament::button type="submit" x-bind:disabled="busy"><span x-show="!busy">Feltöltés és munkamenet létrehozása</span><span x-show="busy" x-cloak>Feltöltés folyamatban…</span></x-filament::button></div>
            </form>
        </details>
        @if($errors->any())
            <div class="catalog-box catalog-warning" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
        @endif
        <div class="catalog-toolbar">
            <label>Munkamenet
                <select wire:model.live="batchId"><option value="">Válasszon…</option>
                    @foreach($batches as $choice)<option value="{{ $choice->id }}">#{{ $choice->id }} – {{ $choice->catalog?->name }} – {{ $choice->name }} ({{ $choice->created_at->format('Y.m.d H:i') }})</option>@endforeach
                </select>
            </label>
            @if($batch)
                <a href="{{ route('admin.catalog-processing.pdf', $batch) }}" class="text-primary-600" target="_blank" rel="noopener">Feltöltött PDF letöltése</a>
                <span class="catalog-note">{{ count($batch->images) }} termékfotó. A feldolgozás nem változtatja a termékek partneroldali láthatóságát.</span>
            @endif
        </div>
        @if($batch)
            <div class="catalog-box">
                <div class="catalog-toolbar">
                    @foreach($operations as $operation => $label)
                        <x-filament::button color="gray" wire:click="start('{{ $operation }}')" wire:loading.attr="disabled" :disabled="$run && in_array($run->status, ['queued','running','applying'])">{{ $label }}</x-filament::button>
                    @endforeach
                    <label>Oldalkép DPI <select wire:model="dpi"><option value="150">150</option><option value="200">200</option><option value="300">300</option></select></label>
                </div>
                <p class="catalog-note" style="margin-top:8px">A gombok előnézetet készítenek, nem módosítják rögtön a törzset. Az 1. művelet külön, átnevezett fotócsomagot készít; a 4. művelet kapcsolja annak képeit a törzshöz. A 2–3. művelet új PDF-verzióval fotóátnevezés nélkül ismételhető. Nincs OCR vagy külső AI-szolgáltatás.</p>
            </div>
            <div class="catalog-toolbar">
                <label>Korábbi futások
                    <select wire:model.live="runId"><option value="">Válasszon…</option>
                        @foreach($runs as $choice)<option value="{{ $choice->id }}">#{{ $choice->id }} – {{ $operations[$choice->operation] }} – {{ static::stateLabel($choice->status) }}</option>@endforeach
                    </select>
                </label>
                @if($run)<strong role="status">{{ static::stateLabel($run->status) }}</strong>@endif
            </div>
        @endif
        @if($run)
            @if($run->error)<div class="catalog-box catalog-warning" role="alert">{{ $run->error }}</div>@endif
            @if(in_array($run->status,['queued','running','applying']))
                <p>A háttérfeladat futására várunk. Ha ez nem változik, ellenőrizni kell a <code>catalog-processing</code> workert. Ezt az oldalt közben elhagyhatja.</p>
            @endif
            @if($run->summary['warnings'] ?? [])
                <details class="catalog-box"><summary>Feldolgozási figyelmeztetések ({{ count($run->summary['warnings']) }})</summary>@foreach($run->summary['warnings'] as $warning)<p>{{ $warning }}</p>@endforeach</details>
            @endif
            <div class="catalog-toolbar">
                <label>Állapot <select wire:model.live="stateFilter"><option value="">Minden állapot</option>@foreach(['proposed','review','missing','unchanged','blocked','diagnostic','applied','rolled_back'] as $state)<option value="{{ $state }}">{{ static::stateLabel($state) }}</option>@endforeach</select></label>
                @if($run->status === 'ready')
                    <x-filament::button color="gray" wire:click="selectAll">Minden szűrt javaslat kijelölése</x-filament::button>
                    <x-filament::button color="gray" wire:click="clearSelection">Kijelölés visszavonása</x-filament::button>
                    <span>{{ count($selected) }} kijelölve</span>
                    @if(auth('web')->user()?->can('Apply:Catalog')){{ $this->applyAction }}@endif
                @endif
                @if($run->status === 'applied' && auth('web')->user()?->can('Apply:Catalog')){{ $this->rollbackAction }}@endif
                @if($run->operation === 'photos' && $run->status === 'applied')
                    <a href="{{ route('admin.catalog-processing.photos', $run) }}" class="text-primary-600">Átnevezett fotók letöltése ZIP-ben</a>
                @endif
            </div>
            @if($items)
                <div style="overflow:auto">
                    <table><thead><tr><th style="width:30px">Kijelölés</th><th>Termék / forrás</th><th>Jelenlegi érték / fotó</th><th>Javaslat / katalógusbeli fotó</th><th>Állapot, ellenőrzés</th><th>Művelet</th></tr></thead><tbody>
                        @forelse($items as $item)
                            <tr wire:key="catalog-item-{{ $item->id }}">
                                <td>@if($run->status === 'ready' && in_array($item->state,['proposed','review']))<input type="checkbox" wire:model.live="selected" value="{{ $item->id }}" aria-label="{{ $item->label }} kijelölése">@endif</td>
                                <td>{{ $item->label }}</td>
                                <td>
                                    @if($item->kind === 'photos')
                                        <a href="{{ route('admin.catalog-processing.image',[$item,'variant'=>'original']) }}" target="_blank" rel="noopener"><img loading="lazy" class="catalog-thumb" src="{{ route('admin.catalog-processing.image',$item) }}" alt="Feltöltött termékfotó"></a>
                                    @elseif($item->kind === 'metadata')
                                        Oldal: {{ $item->before['catalog_page'] ?? '—' }}; sorrend: {{ $item->before['catalog_sort'] ?? '—' }}
                                    @elseif($item->kind === 'pages')
                                        Mappa: {{ $item->before['image_folder'] }}
                                    @else
                                        {{ $item->before['image_url'] ?? 'Nincs képhivatkozás ebben a pozícióban' }}
                                    @endif
                                </td>
                                <td>
                                    @if($item->kind === 'photos')
                                        <strong>{{ $item->proposal['filename'] ?? 'Nincs párosítás' }}</strong><br>
                                        @if($item->evidence['candidates'][0]['file'] ?? null)
                                            <a href="{{ route('admin.catalog-processing.image',[$item,'variant'=>'match']) }}" target="_blank" rel="noopener"><img loading="lazy" class="catalog-thumb" src="{{ route('admin.catalog-processing.image',[$item,'variant'=>'match']) }}" alt="Katalógusbeli fotójavaslat"></a>
                                            <span class="catalog-note">PDF-oldal: {{ $item->evidence['candidates'][0]['page'] }}</span>
                                            <details class="catalog-note"><summary>További képi javaslatok</summary>@foreach($item->evidence['candidates'] as $candidate)<p>{{ $candidate['label'] ?? '' }} – {{ $candidate['score'] }} / 100; PDF: {{ $candidate['page'] }}. oldal</p>@endforeach</details>
                                        @endif
                                    @elseif($item->kind === 'metadata')
                                        Oldal: {{ $item->proposal['catalog_page'] ?? '—' }}; sorrend: {{ $item->proposal['catalog_sort'] ?? '—' }}
                                        @if($item->evidence['hits'])<p class="catalog-note">PDF-oldalak: {{ implode(', ', array_unique(array_column($item->evidence['hits'],'page'))) }}</p>@endif
                                    @elseif($item->kind === 'pages')
                                        {{ $item->proposal['page_count'] }} JPG, {{ $item->evidence['dpi'] }} DPI
                                        <details><summary>Oldalképek ellenőrzése</summary><div class="catalog-toolbar">@foreach($item->evidence['pages'] as $page)<a href="{{ route('admin.catalog-processing.image',[$item,'page'=>$page['page']]) }}" target="_blank" rel="noopener">{{ $page['page'] }}. oldal</a>@endforeach</div></details>
                                    @else
                                        {{ $item->proposal['image_url'] ?? 'Nincs automatikus módosítás' }}
                                    @endif
                                </td>
                                <td><strong>{{ static::stateLabel($item->state) }}</strong>
                                    @if($item->evidence['check'] ?? null)<p>{{ $item->evidence['check'] }}</p>@endif
                                    @if($item->kind === 'photos')<p class="catalog-note">{{ ($item->evidence['method'] ?? '') === 'filename' ? 'Strukturált fájlnév alapján' : 'Képi hasonlósági javaslat' }}. {{ $item->evidence['score'] ?? '—' }} / 100</p>@endif
                                    @if($item->evidence['note'] ?? null)<p class="catalog-note">{{ $item->evidence['note'] }}</p>@endif
                                </td>
                                <td>@if($run->status === 'ready' && in_array($item->kind,['metadata','photos']))<x-filament::button size="xs" color="gray" wire:click="editItem({{ $item->id }})">Javaslat javítása</x-filament::button>@endif</td>
                            </tr>
                        @empty<tr><td colspan="6">Nincs megjeleníthető tétel.</td></tr>@endforelse
                    </tbody></table>
                </div>
                {{ $items->links() }}
            @endif
        @endif
    </div>
    <x-filament::modal id="catalog-proposal-edit" wire:model="isEditing" width="2xl">
        <x-slot name="heading">Javaslat javítása</x-slot>
        <form wire:submit="saveItem" class="catalog-workbench">
            @if($run?->operation === 'metadata')
                <div class="catalog-edit"><label for="proposal-page">Katalógusoldal</label><input id="proposal-page" type="number" min="1" wire:model="edit.catalog_page" required><label for="proposal-sort">Termék sorrendje</label><input id="proposal-sort" type="number" min="0" wire:model="edit.catalog_sort" required></div>
            @elseif($run?->operation === 'photos')
                <div class="catalog-edit">
                    <label for="proposal-product">Termék</label><select id="proposal-product" wire:model.live="edit.product_id" required><option value="">Válasszon…</option>@foreach($products as $product)<option value="{{ $product->id }}">{{ $product->model_code }} – {{ $product->name_hu }}</option>@endforeach</select>
                    <label for="proposal-color">Szín</label><select id="proposal-color" wire:model="edit.color_id" required><option value="">Válasszon…</option>@foreach(($products->firstWhere('id',(int)($edit['product_id'] ?? 0))?->colors ?? []) as $color)<option value="{{ $color->id }}">{{ $color->code }} – {{ $color->name_hu }}</option>@endforeach</select>
                    <label for="proposal-ordinal">Képsorszám</label><input id="proposal-ordinal" type="number" min="0" max="999" wire:model="edit.ordinal" required>
                </div><p class="catalog-note">0 = elsődleges kép, utótag nélkül. 1, 2… = további képek. Az új fájlnevet a rendszer képezi.</p>
            @endif
            <div class="catalog-toolbar"><x-filament::button type="submit">Javaslat mentése</x-filament::button><x-filament::button color="gray" wire:click="$set('isEditing',false)">Mégsem</x-filament::button></div>
        </form>
    </x-filament::modal>
</x-filament-panels::page>
