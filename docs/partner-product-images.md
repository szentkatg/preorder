# Rendelőlapi képgaléria

A rendelőlapon, a megosztott rendelőlapon és a rendelésösszesítőben a terméknév
kattintása böngészőoldali galériát nyit. Nem hívja a szülő Livewire-komponenst,
így nem építi és küldi újra a rendelőtáblázatot vagy annak állapotát.

Megnyitáskor egy azonos eredetű GET-kérés tölti le a címet és a képcsoportokat:

- Bejelentkezve: `partner/orders/{order}/products/{product}/images`.
- Megosztva: `partner/shared-orders/{token}/products/{product}/images`.

A normál kérés frissen ellenőrzi az aktív felhasználót, a rendeléshez való
hozzáférést és a kiválasztott szezont. A megosztott kérés minden megnyitásnál
újra ellenőrzi a megosztás visszavonását, lejáratát, árlista-jogosultságát és a
rendelés zárolását. A terméknek mindkét esetben aktívnak, partneroldalon láthatónak
és a rendelés szezonjához, márkájához és rendelőlaptípusához tartozónak kell lennie.
A válasz privát, nem gyorsítótárazható; nem írja a rendelést vagy a megosztást.

Asztali nézetben a katalógusoldal nagy méretben bal oldalt, a színenként
csoportosított fotók jobbra jelennek meg. Legfeljebb négy szín két sorba,
több szín három sorba kerül; egyetlen szín egy sorba. Egy szín képei egymás
mellett maradnak. A katalógus a fotók esetleges görgetése közben is látható.
Katalógusoldal nélkül a fotók a teljes szélességet használják. Mobilon a
katalógusoldal felül, a színcsoportok alatta, görgethetően helyezkednek el.
A színcsoportok sorrendje a legelső képük meglévő képsorrendjét
követi; egy színen belül a képsorrend, egyezéskor az azonosító dönt. A szín
nélküli általános modellképek külön csoportba kerülnek. A képfájlok és adatbázisbeli
sorrendértékek nem változnak.

Bezáráskor (×, Escape vagy háttér) nincs kérés. A folyamatban lévő letöltést a
galéria megszakítja, a késői válaszokat figyelmen kívül hagyja és visszaadja a
fókuszt a megnyitó gombnak. Sikertelen betöltéskor HU/EN üzenetet mutat. A mobil
nézetben a képek kevesebb oszlopban, ugyanilyen színcsoportokban jelennek meg.
