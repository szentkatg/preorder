<x-filament-panels::page>
    <style>
        .catalog-workbench{display:grid;gap:12px}.catalog-workbench label{font-size:13px}.catalog-workbench select,.catalog-workbench input:not([type=checkbox]){max-width:100%;border:1px solid #6b7280;border-radius:5px;padding:4px 8px;background:transparent}.catalog-toolbar{display:flex;gap:10px;align-items:center;flex-wrap:wrap}.catalog-box{border:1px solid #6b728060;border-radius:8px;padding:12px}.catalog-workbench table{width:100%;border-collapse:collapse;font-size:13px}.catalog-workbench td,.catalog-workbench th{border:1px solid #6b728050;padding:4px 7px;text-align:left;vertical-align:top}.catalog-workbench th{background:#6b728020}.catalog-thumb{width:96px;height:90px;object-fit:contain;background:white}.catalog-note{font-size:12px;opacity:.8}.catalog-warning{color:#dc2626}.catalog-edit{display:grid;grid-template-columns:170px minmax(150px,1fr);gap:8px;align-items:center}
    </style>
    <style>
        .catalog-photo-reference{position:sticky;top:0;align-self:start;z-index:1}.catalog-photo-results{max-height:70vh;overflow-y:auto;overscroll-behavior:contain;padding:2px 6px}.catalog-photo-reference .catalog-context{max-height:62vh}@media(max-width:800px){.catalog-photo-reference .catalog-context{max-height:28vh}.catalog-photo-results{max-height:38vh}}
    </style>
    <style>
        .catalog-badge{display:inline-block;padding:2px 6px;border-radius:4px;background:#15803d20;color:#15803d;font-size:12px;margin:2px}.catalog-photo-layout{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,2fr);gap:16px}.catalog-photo-gallery{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:10px}.catalog-photo-card{border:1px solid #6b728050;border-radius:6px;padding:8px;overflow-wrap:anywhere}.catalog-photo-card img{width:100%;height:130px;object-fit:contain;background:white}.catalog-context{width:100%;max-height:70vh;object-fit:contain;background:white}@media(max-width:800px){.catalog-photo-layout{grid-template-columns:1fr}}
    </style>
    <div class="catalog-workbench" @if(($run && in_array($run->status, ['queued', 'running', 'applying'])) || ($validation && in_array($validation->status, ['queued','running']))) wire:poll.4s @endif>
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
                @if($sourcesAvailable)<a href="{{ route('admin.catalog-processing.pdf', $batch) }}" class="text-primary-600" target="_blank" rel="noopener">Feltöltött PDF letöltése</a>@endif
                <span class="catalog-note">{{ count($batch->images) }} termékfotó. A feldolgozás nem változtatja a termékek partneroldali láthatóságát.</span>
                @if(auth('web')->user()?->can('Apply:Catalog')){{ $this->deleteBatchAction }}@endif
            @endif
        </div>
        @if($batch)
            @if(!$sourcesAvailable)
                <div class="catalog-box" role="status">A feltöltött forrásokat törölték. A napló megmaradt; új feldolgozáshoz töltsön fel új munkamenetet.</div>
            @endif
            @if($validation)
                <div class="catalog-box" role="status" style="border-color:{{ ($validation->summary['duplicates'] ?? []) || $validation->status === 'failed' || ($validation->summary['matched_models'] ?? null) === 0 ? '#dc2626' : '#16a34a' }}">
                    <strong>Feltöltött katalógus modellkód-ellenőrzése</strong>
                    @if(in_array($validation->status, ['queued','running']))
                        <p>Az ellenőrzés háttérben folyamatban van. Várja meg a befejezést.</p>
                    @elseif($validation->status === 'failed')
                        <p class="catalog-warning">Az ellenőrzés nem fejeződött be: {{ $validation->error }}</p>
                    @elseif(($validation->summary['matched_models'] ?? null) === 0)
                        @if($validation->summary['excluded_model_hits'] ?? 0)
                            <p class="catalog-warning">Csak fotóra írt modellkódokat találtunk; ezeket kihagytuk. Nyissa meg az ellenőrzés futását, és nézze át a kihagyott modellfeliratok listáját.</p>
                        @else
                            <p class="catalog-warning">Nem találtunk törzsbeli modellkódot; ez nem igazolja, hogy a katalógus hibátlan. Ellenőrizze a szezont, márkát és rendelőlaptípust. Képként mentett PDF helyett szöveget megőrző változat szükséges.</p>
                        @endif
                    @elseif($validation->summary['duplicates'] ?? [])
                        <p class="catalog-warning">Ismétlődő vagy ütköző modellkódot találtunk. Ellenőrizze, hogy nem több különböző modell kapta-e ugyanazt a kódot. A szándékos ismétlés is megjelenik itt.</p>
                        <table><thead><tr><th>Modellkód</th><th>Törzsbeli modellnév</th><th>Előfordulások</th><th>PDF-oldalak</th></tr></thead><tbody>
                            @foreach($validation->summary['duplicates'] as $duplicate)
                                <tr><td>{{ $duplicate['model_code'] }}</td><td>{{ implode(', ', $duplicate['names']) }}</td><td>{{ $duplicate['occurrences'] }}</td><td>{{ implode(', ', array_unique(array_column($duplicate['hits'], 'page'))) }}</td></tr>
                            @endforeach
                        </tbody></table>
                    @else
                        <p>Az ellenőrzés elkészült. A katalógushoz tartozó {{ $validation->summary['checked_models'] ?? 0 }} törzsbeli modell kódjai között nem találtunk ismétlődést a PDF-ben.</p>
                    @endif
                    <p class="catalog-note">A vizsgálat a kiválasztott szezon, márka és rendelőlaptípus terméktörzsben szereplő modellkódjaira vonatkozik. Az ismeretlen kódokat nem ellenőrzi.</p>
                </div>
            @endif
            <div class="catalog-box">
                <div class="catalog-toolbar">
                    @foreach($operations as $operation => $label)
                        <x-filament::button color="gray" wire:click="start('{{ $operation }}')" wire:loading.attr="disabled" :disabled="!$sourcesAvailable || ($run && in_array($run->status, ['queued','running','applying'])) || ($validation && in_array($validation->status,['queued','running']))">{{ $label }}</x-filament::button>
                    @endforeach
                    <label>Oldalkép DPI <select wire:model="dpi"><option value="150">150</option><option value="200">200</option><option value="300">300</option></select></label>
                </div>
                @if($sourcesAvailable)
                    <div class="catalog-toolbar" style="margin-top:8px">{{ $this->recalculateMetadataAction }}</div>
                    <p class="catalog-note">Javított oldaleltolás után ezzel a gombbal készíthet új előnézetet, a PDF ismételt feltöltése nélkül.</p>
                @endif
                <p class="catalog-note" style="margin-top:8px">A gombok előnézetet készítenek, nem módosítják rögtön a törzset. Az 1. művelet külön, átnevezett fotócsomagot készít; a 4. művelet kapcsolja annak képeit a törzshöz. A 2–3. művelet új PDF-verzióval fotóátnevezés nélkül ismételhető. Nincs OCR vagy külső AI-szolgáltatás.</p>
            </div>
            <div class="catalog-toolbar">
                <label>Keresés szótöredékkel <input type="search" wire:model="search" wire:change="applyFilters" wire:keydown.enter.prevent="applyFilters" placeholder="Forrás- vagy célfájlnév, modellkód, terméknév, szín"></label>
                <x-filament::button color="gray" wire:click="applyFilters">Keresés</x-filament::button>
                <label>Találatok oldalanként <select wire:model.live="perPage"><option value="25">25</option><option value="50">50</option><option value="100">100</option></select></label>
                <label>Korábbi futások
                    <select wire:model.live="runId"><option value="">Válasszon…</option>
                        @foreach($runs as $choice)<option value="{{ $choice->id }}">#{{ $choice->id }} – {{ $operations[$choice->operation] }} – {{ static::stateLabel($choice->status) }}</option>@endforeach
                    </select>
                </label>
                @if($run)<strong role="status">{{ static::stateLabel($run->status) }}</strong>@endif
            </div>
        @endif
        @if($run)
            @if($backgroundItems?->total())
                <details class="catalog-box">
                    <summary style="cursor:pointer;font-weight:600">Képre írt és bizonytalan modellfeliratok ({{ $backgroundItems->total() }})</summary>
                    <p class="catalog-note">A „Kihagyva” találatok nem számítanak bele az oldalszámba, sorrendbe és ismétlődésvizsgálatba. Az „Ellenőrizendő” találatokat megtartottuk. Ez a lista csak ellenőrzésre szolgál, nem alkalmaz törzsadat-módosítást.</p>
                    <table><thead><tr><th>Modell / név</th><th>Fizikai PDF-oldal</th><th>Döntés</th><th>Indoklás</th></tr></thead><tbody>
                        @foreach($backgroundItems as $backgroundItem)
                            <tr wire:key="background-{{ $backgroundItem->id }}"><td>{{ $backgroundItem->label }}</td>
                                <td>@if($sourcesAvailable)<a href="{{ route('admin.catalog-processing.pdf', $batch) }}#page={{ (int) ($backgroundItem->evidence['page'] ?? 1) }}" target="_blank" rel="noopener">{{ $backgroundItem->evidence['page'] ?? '—' }}</a>@else{{ $backgroundItem->evidence['page'] ?? '—' }}@endif</td>
                                <td>{{ ($backgroundItem->evidence['background_status'] ?? '') === 'excluded' ? 'Kihagyva – képre írt felirat' : 'Ellenőrizendő – megtartott találat' }}</td>
                                <td>{{ $backgroundItem->evidence['background']['reason'] ?? 'Bizonytalan háttér.' }}</td></tr>
                        @endforeach
                    </tbody></table>
                    {{ $backgroundItems->links() }}
                </details>
            @endif
            @if($run->error)<div class="catalog-box catalog-warning" role="alert">{{ $run->error }}</div>@endif
            @if(isset($run->summary['cleanup']))
                <div class="catalog-box" role="status">{{ ($run->summary['cleanup']['complete'] ?? false) ? 'A futás munkafájljait törölték.' : 'A takarítás nem fejeződött be; újrapróbálható.' }} A napló és a közzétett fájlok megmaradtak. Ez az előnézet már nem alkalmazható.</div>
            @endif
            @if($run->status === 'applying')
                <div class="catalog-box" role="status" style="border-color:#d97706"><strong>A módosítások mentése folyamatban van.</strong> Az adatokat csak a sikeres befejezésről szóló visszajelzés után ellenőrizze.</div>
            @elseif(!$run->error && ($run->summary['last_application'] ?? null))
                <div class="catalog-box" role="status" style="border-color:#16a34a;color:#16a34a"><strong>A legutóbbi mentés sikeresen befejeződött. {{ $run->summary['last_application']['count'] }} tétel adatai frissültek, most már ellenőrizhetők.</strong>
                    @if($run->summary['last_application']['remaining'])<p>Még {{ $run->summary['last_application']['remaining'] }} alkalmazható javaslat maradt; ezek külön is kijelölhetők.</p>@endif
                </div>
            @endif
            @if(in_array($run->status,['queued','running','applying']))
                <p>A háttérfeladat futására várunk. Ha ez nem változik, ellenőrizni kell a <code>catalog-processing</code> workert. Ezt az oldalt közben elhagyhatja.</p>
            @endif
            @if($run->summary['warnings'] ?? [])
                <details class="catalog-box"><summary>Feldolgozási figyelmeztetések ({{ count($run->summary['warnings']) }})</summary>@foreach($run->summary['warnings'] as $warning)<p>{{ $warning }}</p>@endforeach</details>
            @endif
            @if($run->operation === 'photos' && $this->reviewable($run))
                <p class="catalog-note">A „Nincs biztos találat” státuszú fotók is kijelölhetők és tömegesen elfogadhatók, ha van modell- és színjavaslatuk. A megerősítés külön figyelmeztet ezekre. Modell/szín nélküli fotónál előbb a „Javaslat javítása” gombbal adja meg a párosítást.</p>
            @endif
            @if($run->operation === 'metadata' && ($run->summary['contents'] ?? []))
                <details class="catalog-box"><summary>Felismert tartalomjegyzék – nyomtatott oldalszámok szerint</summary>
                    <p class="catalog-note">A tartalomjegyzék hibás oldalszámait nem toljuk el automatikusan. Ellenőrizze a besorolást; a termék javaslata kézzel javítható. A csoport a következő kezdőoldal előtti lapig érvényes.</p>
                    <table><thead><tr><th>TOC PDF-oldal</th><th>Nyomtatott kezdőoldal</th><th>Katalóguscsoport</th><th>Csoportsorrend</th></tr></thead><tbody>
                    @foreach($run->summary['contents'] as $entry)<tr><td>{{ $entry['toc_pdf_page'] }}</td><td>{{ $entry['start'] }}</td><td>{{ $entry['name'] ?? 'Index / mérettáblázat – nem termékcsoport' }} @if($entry['ambiguous'])<strong class="catalog-warning">Ütköző tartalomjegyzék</strong>@endif</td><td>{{ $entry['sort'] }}</td></tr>@endforeach
                    </tbody></table>
                </details>
            @endif
            <div class="catalog-toolbar">
                <label>Állapot <select wire:model.live="stateFilter"><option value="">Minden állapot</option>@foreach(['proposed','review','missing','unchanged','blocked','diagnostic','applied','rolled_back','superseded'] as $state)<option value="{{ $state }}">{{ static::stateLabel($state) }}</option>@endforeach</select></label>
                <label>Rendezés <select wire:model.live="sortBy">@foreach(static::sortOptions() as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
                <label>Irány <select wire:model.live="sortDirection"><option value="asc">Növekvő</option><option value="desc">Csökkenő</option></select></label>
                <span wire:loading wire:target="applyFilters,stateFilter,sortBy,sortDirection">Lista frissítése…</span>
                @if($this->reviewable($run) && $run->operation !== 'validation')
                    <x-filament::button color="gray" wire:click="selectAll">Minden szűrt alkalmazható javaslat kijelölése</x-filament::button>
                    <x-filament::button color="gray" wire:click="clearSelection">Kijelölés visszavonása</x-filament::button>
                    <span>{{ count($selected) }} kijelölve</span>
                    @if(auth('web')->user()?->can('Apply:Catalog')){{ $this->applyAction }}@endif
                @endif
                @if(auth('web')->user()?->can('Apply:Catalog'))
                    @if(in_array($run->status, ['ready','applied']) && $run->items()->where('state','applied')->exists()){{ $this->rollbackAction }}@endif
                    @if(!in_array($run->status, ['queued','running','applying']))
                        {{ $this->cleanRunAction }}
                        @if(isset($run->summary['cleanup']) && $sourcesAvailable){{ $this->cleanSourcesAction }}@endif
                    @endif
                @endif
                @if($run->operation === 'photos' && in_array($run->status, ['ready','applied']) && $run->items()->where('state','applied')->exists())
                    <a href="{{ route('admin.catalog-processing.photos', $run) }}" class="text-primary-600">Átnevezett fotók letöltése ZIP-ben</a>
                @endif
            </div>
            @if($items)
                <div style="overflow:auto">
                    <p class="catalog-note">{{ $items->total() }} szűrt találat. A rendezés a teljes találati listára érvényes.</p>
                    @php($pageSelectionIds = $items->pluck('id')->map(fn ($id) => (string) $id)->all())
                    <table><thead><tr><th style="width:30px"><input type="checkbox" aria-label="Az oldalon megjelenített sorok kijelölése" x-data wire:key="catalog-page-selection-{{ md5(implode(',', $pageSelectionIds)) }}" x-bind:checked="@js($pageSelectionIds).length > 0 && @js($pageSelectionIds).every(id => $wire.selected.map(String).includes(id))" x-effect="$el.indeterminate = @js($pageSelectionIds).some(id => $wire.selected.map(String).includes(id)) && !@js($pageSelectionIds).every(id => $wire.selected.map(String).includes(id))" x-on:change="$wire.togglePageSelection($event.target.checked)" @disabled(!$pageSelectionIds)></th><th><button type="button" wire:click="sortItems('label')">Termék / forrás ↕</button></th><th>Jelenlegi érték / fotó</th><th><button type="button" wire:click="sortItems('model_code')">Javaslat / katalógusbeli fotó ↕</button></th><th><button type="button" wire:click="sortItems('state')">Állapot, ellenőrzés ↕</button></th><th>Művelet</th></tr></thead><tbody>
                        @forelse($items as $item)
                            <tr wire:key="catalog-item-{{ $item->id }}">
                                <td><input type="checkbox" wire:model.live="selected" value="{{ $item->id }}" aria-label="{{ $item->label }} kijelölése"></td>
                                <td>{{ $item->label }}</td>
                                <td>
                                    @if($item->kind === 'photos')
                                        @if(isset($run->summary['cleanup']) && ($item->applied['image_url'] ?? null))
                                            <a href="{{ asset($item->applied['image_url']) }}" target="_blank" rel="noopener"><img loading="lazy" class="catalog-thumb" src="{{ asset($item->applied['image_url']) }}" alt="Közzétett termékfotó"></a>
                                        @elseif(isset($run->summary['cleanup']))
                                            <span class="catalog-note">Az előnézeti képet törölték.</span>
                                        @else
                                            <a href="{{ route('admin.catalog-processing.image',[$item,'variant'=>'original']) }}" target="_blank" rel="noopener"><img loading="lazy" class="catalog-thumb" src="{{ route('admin.catalog-processing.image',$item) }}" alt="Feltöltött termékfotó"></a>
                                        @endif
                                    @elseif($item->kind === 'validation')
                                        {{ implode(', ', $item->evidence['names'] ?? []) }}
                                    @elseif($item->kind === 'metadata')
                                        Oldal: {{ $item->before['catalog_page'] ?? '—' }}; sorrend: {{ $item->before['catalog_sort'] ?? '—' }}
                                        @if(array_key_exists('catalog_group_name_hu', $item->before))
                                            <p>Csoport: {{ $item->before['catalog_group_name_hu'] ?? '—' }} ({{ $item->before['catalog_group_sort'] ?? 0 }})</p><p>Exkluzivitás: {{ $item->before['exclusivity'] ?? '—' }}</p>
                                        @endif
                                    @elseif($item->kind === 'pages')
                                        Mappa: {{ $item->before['image_folder'] }}
                                    @else
                                        {{ $item->before['image_url'] ?? 'Nincs képhivatkozás ebben a pozícióban' }}
                                    @endif
                                </td>
                                <td>
                                    @if($item->kind === 'photos')
                                        <strong>{{ $item->proposal['filename'] ?? 'Nincs párosítás' }}</strong><br>
                                        <p>{{ $item->product?->model_code ?? 'Modell még nincs kiválasztva' }} {{ $item->product?->name_hu }} / {{ $item->color?->name_hu ?? 'Szín még nincs kiválasztva' }}</p>
                                        @if(!isset($run->summary['cleanup']) && ($item->evidence['candidates'][0]['file'] ?? null))
                                            <a href="{{ route('admin.catalog-processing.image',[$item,'variant'=>'match']) }}" target="_blank" rel="noopener"><img loading="lazy" class="catalog-thumb" src="{{ route('admin.catalog-processing.image',[$item,'variant'=>'match']) }}" alt="Katalógusbeli fotójavaslat"></a>
                                            <span class="catalog-note">PDF-oldal: {{ $item->evidence['candidates'][0]['page'] }}</span>
                                            <details class="catalog-note"><summary>További képi javaslatok</summary>@foreach($item->evidence['candidates'] as $candidate)<p>{{ $candidate['label'] ?? '' }} – {{ $candidate['score'] }} / 100; PDF: {{ $candidate['page'] }}. oldal</p>@endforeach</details>
                                        @endif
                                    @elseif($item->kind === 'validation')
                                        Előfordulás: {{ $item->evidence['occurrences'] }}; PDF-oldalak: {{ implode(', ', array_unique(array_column($item->evidence['hits'], 'page'))) }}
                                    @elseif($item->kind === 'metadata')
                                        Oldal: {{ $item->proposal['catalog_page'] ?? '—' }}; sorrend: {{ $item->proposal['catalog_sort'] ?? '—' }}
                                        @if(array_key_exists('catalog_group_name_hu', $item->proposal))
                                            <p>Csoport: <strong>{{ $item->proposal['catalog_group_name_hu'] ?? '—' }}</strong> ({{ $item->proposal['catalog_group_sort'] ?? 0 }})</p><p>Exkluzivitás: <strong>{{ $item->proposal['exclusivity'] ?? '—' }}</strong></p>
                                        @endif
                                        @if($item->evidence['hits'])<p class="catalog-note">PDF-oldalak: {{ implode(', ', array_unique(array_column($item->evidence['hits'],'page'))) }}</p>@endif
                                        @if($item->evidence['metadata'] ?? [])
                                            <p class="catalog-note">Oldalszám forrása: {{ $item->evidence['metadata']['page_source'] === 'footer' ? 'nyomtatott lábléc' : 'beállított oldaleltolás (ellenőrizendő)' }}.</p>
                                            @if(($item->evidence['metadata']['footer']['number'] ?? null) !== null)<p class="catalog-note">Felismert nyomtatott oldalszám: {{ $item->evidence['metadata']['footer']['number'] }}.</p>@endif
                                            @if($item->evidence['metadata']['group'] ?? null)<p class="catalog-note">Tartalomjegyzék: {{ $item->evidence['metadata']['group']['toc_pdf_page'] }}. PDF-oldal; kezdőoldal: {{ $item->evidence['metadata']['group']['start'] }}.</p>@endif
                                            @foreach($item->evidence['metadata']['issues'] ?? [] as $issue)<p class="catalog-warning">{{ $issue }}</p>@endforeach
                                        @endif
                                        @if($item->evidence['manual_metadata'] ?? false)<p class="catalog-note">Kézzel javított javaslat; a felismerés forrásadatai megmaradtak.</p>@endif
                                    @elseif($item->kind === 'pages')
                                        {{ $item->proposal['page_count'] }} JPG, {{ $item->evidence['dpi'] }} DPI
                                        @if(!isset($run->summary['cleanup']))<details><summary>Oldalképek ellenőrzése</summary><div class="catalog-toolbar">@foreach($item->evidence['pages'] as $page)<a href="{{ route('admin.catalog-processing.image',[$item,'page'=>$page['page']]) }}" target="_blank" rel="noopener">{{ $page['page'] }}. oldal</a>@endforeach</div></details>@endif
                                    @else
                                        {{ $item->proposal['image_url'] ?? 'Nincs automatikus módosítás' }}
                                    @endif
                                </td>
                                <td><strong>{{ static::stateLabel($item->state) }}</strong>
                                    @if($item->evidence['check'] ?? null)<p>{{ $item->evidence['check'] }}</p>@endif
                                    @if($item->kind === 'photos')
                                        @php($identity = $item->evidence['identity'] ?? [])
                                        @if(($identity['model_identified'] ?? (($item->evidence['method'] ?? '') === 'filename')) && ($identity['product_id'] ?? $item->product_id) == $item->product_id)<span class="catalog-badge">Modell azonosított – fájlnévből</span>@endif
                                        @if(($identity['color_identified'] ?? (($item->evidence['method'] ?? '') === 'filename')) && ($identity['color_id'] ?? $item->color_id) == $item->color_id)<span class="catalog-badge">Szín azonosított – fájlnévből {{ $identity['color_name'] ?? '' }}</span>@endif
                                        <p class="catalog-note">{{ in_array($item->evidence['method'] ?? '', ['filename','filename_model','filename_color']) ? 'Fájlnévből felismert adatok elsőbbségével' : 'Képi hasonlósági javaslat' }}. {{ $item->evidence['score'] ?? '—' }} / 100</p>
                                        @foreach($identity['issues'] ?? [] as $issue)<p class="catalog-warning">{{ $issue }}</p>@endforeach
                                        @if($item->evidence['edits'] ?? [])<p class="catalog-note">Kézzel javított párosítás.</p>@endif
                                    @endif
                                    @if($item->evidence['note'] ?? null)<p class="catalog-note">{{ $item->evidence['note'] }}</p>@endif
                                </td>
                                <td>
                                    @if($this->reviewable($run) && $item->kind === 'photos' && $item->isApplicable() && auth('web')->user()?->can('Apply:Catalog'))<x-filament::button size="xs" color="success" wire:click="applyItem({{ $item->id }})">Alkalmazás</x-filament::button>@endif
                                    @if($this->reviewable($run) && in_array($item->kind,['metadata','photos']) && !in_array($item->state,['applied','rolled_back','superseded']))<x-filament::button size="xs" color="gray" wire:click="editItem({{ $item->id }})">Javaslat javítása</x-filament::button>@endif
                                    @if($item->kind === 'photos' && $item->state === 'applied' && in_array($run->status,['ready','applied']) && auth('web')->user()?->can('Apply:Catalog'))<x-filament::button size="xs" color="warning" wire:click="editItem({{ $item->id }})">Hozzárendelés módosítása</x-filament::button>@endif
                                    @if($item->evidence['reassigned_to_photo'] ?? null)<p class="catalog-note">Új párosítás: #{{ $item->evidence['reassigned_to_photo'] }}. A korábbi adatok naplóként megmaradtak.</p>@endif
                                </td>
                            </tr>
                        @empty<tr><td colspan="6">Nincs megjeleníthető tétel.</td></tr>@endforelse
                    </tbody></table>
                </div>
                <x-filament::pagination :paginator="$items" />
            @endif
            @if($missingProducts)
                <section class="catalog-box">
                    <h2 style="font-weight:600">Kép nélküli termékek ({{ $missingProducts->total() }})</h2>
                    <p class="catalog-note">Modell–szín párok, amelyekhez ebben a fotófutásban még nincs fotójavaslat, és nincs aktív törzsbeli képhivatkozás sem. Egy modell több hiányzó színnel több sorban szerepel. A keresés ezt a listát is szűri. A meglévő képeket ez nem törli.</p>
                    <table><thead><tr><th>Modell</th><th>Név</th><th>Színkód / szín</th><th>Katalógusoldal</th><th>Művelet</th></tr></thead><tbody>
                        @forelse($missingProducts as $missingColor)
                            <tr wire:key="catalog-missing-color-{{ $missingColor->id }}"><td>{{ $missingColor->product->model_code }}</td><td>{{ $missingColor->product->name_hu }}</td><td>{{ $missingColor->code }} – {{ $missingColor->name_hu }}</td><td>{{ $missingColor->product->catalog_page ?? '—' }}</td><td>@if($this->reviewable($run))<x-filament::button size="xs" wire:click="findPhoto({{ $missingColor->product_id }}, {{ $missingColor->id }})">Kép keresése</x-filament::button>@endif</td></tr>
                        @empty<tr><td colspan="5">Minden szűrt modell–szín párhoz van fotójavaslat vagy aktív képhivatkozás.</td></tr>@endforelse
                    </tbody></table>
                    <x-filament::pagination :paginator="$missingProducts" />
                </section>
            @endif
        @endif
    </div>
    <x-filament::modal id="catalog-proposal-edit" width="2xl" x-on:modal-closed.window="if ($event.detail.id === 'catalog-proposal-edit' && $wire.isEditing) $wire.closeEditor()">
        <x-slot name="heading">{{ $editingAppliedPhoto ? 'Alkalmazott fotó hozzárendelésének módosítása' : 'Javaslat javítása' }}</x-slot>
        <form wire:submit="saveItem" class="catalog-workbench">
            @if($errors->any())<div class="catalog-warning" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
            @if($run?->operation === 'metadata')
                <div class="catalog-edit">
                    <label for="proposal-page">Nyomtatott katalógusoldal</label><input id="proposal-page" type="number" min="1" wire:model="edit.catalog_page" required>
                    <label for="proposal-sort">Termék sorrendje</label><input id="proposal-sort" type="number" min="0" wire:model="edit.catalog_sort" required>
                    @if(array_key_exists('catalog_group_name_hu', $edit))
                        <label for="proposal-group">Katalóguscsoport</label><input id="proposal-group" type="text" maxlength="255" wire:model="edit.catalog_group_name_hu">
                        <label for="proposal-group-sort">Csoport sorrendje</label><input id="proposal-group-sort" type="number" min="0" wire:model="edit.catalog_group_sort" required>
                        <label for="proposal-exclusivity">Exkluzivitás</label><select id="proposal-exclusivity" wire:model="edit.exclusivity"><option value="">Üres – nincs jelölés</option><option value="Normál AH">Normál AH – ACTIVE</option><option value="Normál TC">Normál TC – CASUAL</option>@if(!empty($edit['exclusivity']) && !in_array($edit['exclusivity'], ['Normál AH','Normál TC']))<option value="{{ $edit['exclusivity'] }}">{{ $edit['exclusivity'] }} (meglévő érték)</option>@endif</select>
                    @endif
                </div>
                <p class="catalog-note">A mentés csak a javaslatot módosítja. A törzs a kijelölt javaslatok alkalmazásakor frissül. Az oldaleltolás ütközését a katalógustörzsben kell rendezni, majd az „Újraszámítás a jelenlegi oldaleltolással” gombbal új előnézetet készíteni.</p>
            @elseif($run?->operation === 'photos')
                <div class="catalog-edit">
                    <label for="proposal-product">Termék</label><select id="proposal-product" wire:model.live="edit.product_id" required><option value="">Válasszon…</option>@foreach($products as $product)<option value="{{ $product->id }}">{{ $product->model_code }} – {{ $product->name_hu }}</option>@endforeach</select>
                    @error('edit.product_id')<p id="proposal-product-error" class="catalog-warning" role="alert" style="grid-column:1/-1">{{ $message }}</p>@enderror
                    <label for="proposal-color">Szín</label><select id="proposal-color" wire:key="catalog-proposal-color-{{ $editingId ?? 'none' }}-{{ (int)($edit['product_id'] ?? 0) }}" wire:model.live="edit.color_id" wire:loading.attr="disabled" wire:target="edit.product_id" required><option value="">Válasszon…</option>@foreach(($products->firstWhere('id',(int)($edit['product_id'] ?? 0))?->colors ?? []) as $color)<option value="{{ $color->id }}">{{ $color->code }} – {{ $color->name_hu }}</option>@endforeach</select>
                    @error('edit.color_id')<p id="proposal-color-error" class="catalog-warning" role="alert" style="grid-column:1/-1">{{ $message }}</p>@enderror
                    <label for="proposal-ordinal">Képsorszám</label><input id="proposal-ordinal" type="number" min="0" max="999" wire:model="edit.ordinal" required>
                </div><p class="catalog-note">Modellváltás után válassza ki újra a színt. 0 = elsődleges kép, utótag nélkül. 1, 2… = további képek. Az új fájlnevet a rendszer képezi.</p>
            @endif
            @if($editingAppliedPhoto)
                <p class="catalog-warning">Ez már alkalmazott párosítás. Ha a fotó a terméktörzsbe is bekerült, a hivatkozását az új modellhez és színhez helyezzük át. Más képeket nem írunk felül. A régi képfájl és a módosítás előzménye megmarad. Ha még csak a fotócsomagot alkalmazta, a törzshöz továbbra is a 4. művelet szükséges.</p>
                <label><input type="checkbox" wire:model="edit.confirm_reassignment"> Megerősítem az alkalmazott fotó hozzárendelésének módosítását.</label>
            @endif
            <div class="catalog-toolbar"><x-filament::button type="submit">{{ $editingAppliedPhoto ? 'Áthelyezés alkalmazása' : 'Javaslat mentése' }}</x-filament::button><x-filament::button type="button" color="gray" wire:click="closeEditor">Mégsem</x-filament::button></div>
        </form>
    </x-filament::modal>
    <x-filament::modal id="catalog-photo-picker" width="7xl" x-on:modal-closed.window="if ($event.detail.id === 'catalog-photo-picker' && $wire.photoProductId) $wire.closePhotoPicker()">
        <x-slot name="heading">Szabad fotó hozzárendelése</x-slot>
        @if($photoProduct)
            <div class="catalog-workbench">
                <h3 style="font-weight:600">{{ $photoProduct->model_code }} – {{ $photoProduct->name_hu }}</h3>
                @if($errors->any())<div class="catalog-warning" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
                <label>Szín <select wire:model.live="photoColorId"><option value="">Válasszon színt…</option>@foreach($photoProduct->colors as $color)<option value="{{ $color->id }}">{{ $color->code }} – {{ $color->name_hu }}</option>@endforeach</select></label>
                <div class="catalog-photo-layout">
                    <div class="catalog-photo-reference bg-white dark:bg-gray-900">
                        <h4>A modell katalógusoldala</h4>
                        @if($photoContext)
                            <a href="{{ $photoContext['url'] }}" target="_blank" rel="noopener"><img class="catalog-context" src="{{ $photoContext['url'] }}" alt="A modell releváns katalógusoldala"></a><p class="catalog-note">{{ $photoContext['page'] }}. PDF-oldal. Kattintással nagyítható.</p>
                        @else
                            <p class="catalog-note">Ehhez a modellhez nincs elérhető oldalkép. Ha ez korábbi futás, készítsen új fotóelőnézetet; a friss előnézet a PDF-ből készíti az oldalképet.</p>
                        @endif
                    </div>
                    <div class="catalog-photo-results" tabindex="0" aria-label="Szabad képek görgethető listája">
                        <label>Keresés a szabad képek fájlnevében <input type="search" wire:model="photoSearch" wire:change="applyPhotoFilters" wire:keydown.enter.prevent="applyPhotoFilters"></label>
                        <p class="catalog-note">A még meg nem erősített képi javaslatok is választhatók. A biztos fájlnévpárosítások, kézzel mentett és már alkalmazott képek nem szabadok. {{ $freePhotos->total() }} kép.</p>
                        <div class="catalog-photo-gallery">
                            @forelse($freePhotos as $freePhoto)
                                <div class="catalog-photo-card" wire:key="free-photo-{{ $freePhoto->id }}">
                                    <a href="{{ route('admin.catalog-processing.image',[$freePhoto,'variant'=>'original']) }}" target="_blank" rel="noopener"><img loading="lazy" src="{{ route('admin.catalog-processing.image',$freePhoto) }}" alt="{{ $freePhoto->label }}"></a>
                                    <p>{{ $freePhoto->label }}</p>
                                    @if($freePhoto->product)<p class="catalog-note">Eddigi modelljavaslat: {{ $freePhoto->product->model_code }} – {{ $freePhoto->product->name_hu }}</p>@endif
                                    <x-filament::button size="xs" wire:click="choosePhoto({{ $freePhoto->id }})" wire:loading.attr="disabled" :disabled="!$photoColorId">Ezt a képet választom</x-filament::button>
                                </div>
                            @empty<p>Nincs választható szabad kép ezzel a kereséssel.</p>@endforelse
                        </div>
                        <x-filament::pagination :paginator="$freePhotos" />
                    </div>
                </div>
                <x-filament::button color="gray" wire:click="closePhotoPicker">Bezárás</x-filament::button>
            </div>
        @endif
    </x-filament::modal>
</x-filament-panels::page>
