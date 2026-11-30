<div style="display:grid;gap:12px">
    <p><strong>{{ $plan['files'] }} fájl, {{ number_format($plan['bytes'] / 1048576, 2, ',', ' ') }} MB</strong> törölhető a privát munkakönyvtárakból.</p>
    <ul>@foreach($plan['targets'] as $target)<li>{{ $target['relative'] }}</li>@endforeach</ul>
    <p>A törlés végleges. Az adott futás előnézeti képei megszűnnek, és az előnézet többé nem javítható vagy alkalmazható. Új feldolgozáshoz új futás szükséges.</p>
    @if($plan['sources'])<p><strong>A feltöltött PDF és eredeti termékfotók is törlődnek.</strong> Új futás csak új feltöltésből készíthető.</p>@endif
    <p>A terméktörzs, a műveleti napló, a már közzétett képek, a katalógus PDF-je és oldalképei változatlanul megmaradnak. Ez a művelet csak a feldolgozási munkaterületet takarítja.</p>
</div>
