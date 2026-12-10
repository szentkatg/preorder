<div style="display:grid;gap:12px">
    <p><strong>#{{ $plan['batch_id'] }} – {{ $plan['name'] }}</strong></p>
    <p>{{ $plan['runs'] }} futás, {{ $plan['items'] }} feldolgozási tétel és
        <strong>{{ $plan['files'] }} privát fájl ({{ number_format($plan['bytes'] / 1048576, 2, ',', ' ') }} MB)</strong> törlődik.</p>
    <ul>@foreach($plan['targets'] as $target)<li>{{ $target['relative'] }}</li>@endforeach</ul>
    <p><strong>A törlés végleges.</strong> A feltöltött eredeti PDF, termékfotók, minden futás munkafájljai és előnézetei,
        valamint a munkamenet és futásainak adatbázisbeli adatai is törlődnek. Nem kell előbb egyenként takarítani a futásokat.</p>
    <p>A még nem alkalmazott javaslatok elvesznek. A törölt futások többé nem folytathatók és nem vonhatók vissza.
        Új feldolgozáshoz új feltöltés szükséges.</p>
    <p><strong>A már rögzített termék-hozzárendelések, termékadatok, képhivatkozások, közzétett fotók,
        katalógus-PDF és oldalképek megmaradnak.</strong> A nyilvános fájlok nem törlési célpontok.</p>
</div>
