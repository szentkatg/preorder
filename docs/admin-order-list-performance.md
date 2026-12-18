# Admin Orders lista: összesítő oszlopok

A lista lekérdezése `withAdminTotals()` projekcióval kéri le a három értéket.
Az adatbázis rendelésenként összegzi a rendelt egységeket, a gyűjtőtartalommal
szorzott tényleges darabszámot és a **mentett `order_items.line_total` értékeket**.
Nem tölti be a rendelési tételeket és nem indít SKU-nként/gyűjtőnként külön SQL-t.
Az aktuális árlista nem módosítja az adminban megjelenő rendelési értéket.

A gyűjtők komponensei előre csoportosított allekérdezésből jönnek; több komponens
nem sokszorozza meg a rendelési sort. Hiányzó, nulla vagy negatív gyűjtőtartalomnál
a korábbi accessorhoz igazodva a rendelt mennyiség számít. Üres rendelés: 0/0/0.

A projekció az `admin_total_*` aliasokat adja a modellhez. A három régi accessor
ezeket használja, ha jelen vannak; más lekérdezések és modellek változatlanul
működnek. Nincs globális scope, séma- vagy adatváltozás, és nincs összegcache.
Új lekérdezés mindig a jelenlegi mentett rendelési tételeket összegzi.

A rendezés és az oszlopkeresés ugyanazokat az SQL-kifejezéseket használja.
Az Excel-export a tábla lekérdezését örökli, így a kikapcsolt oszlopok kezelésének
megtartásával, tételenkénti lekérdezések nélkül működik. A lapozás és a jogosultságok
nem változnak. Ez külön útvonal a partnerportál aktuális árlistás összesítésétől.

2026-12-16-i, elkülönített, csak olvasó mérés a tesztben, `PRP00001700` szűréssel:
5 rendelés / 2931 tételsor. A korábbi ténylegesdarab-számítás 5862 lekérdezést
és 15,71 másodpercet igényelt. Az új projekció mindhárom összesítő értéket
1 lekérdezéssel, 19,67 ms alatt adta vissza; minden vizsgált érték egyezett.
Ez az oszlopértékek előállítása, nem a teljes böngészős oldalbetöltés mérése.
A méréskor az új alkalmazáskód még nem volt kitelepítve, üzleti adat nem változott.

## Könnyített megjelenítés

Az Orders lista megtekintés/szerkesztés művelete továbbra is a Filament eredeti
`ViewAction` / `EditAction` jogosultságellenőrzését és az eredeti céloldalakat
használja. A normál GET navigációhoz kisebb, feliratos link készül: soronként nem
generálunk újra SVG-ikonokat és Livewire-művelethez tartozó attribútumokat.
Letiltott, modális, megerősítést kérő vagy POST műveletnél az eredeti megjelenítő
marad. A tiltott művelethez nem készül link; a céloldal saját jogosultságellenőrzése
is megmarad. A link felirata és URL-je HTML-escape-elt.

A sor céloldalát közvetlenül, a rendelés megtekintési, majd szerkesztési
jogosultságával oldjuk fel. Nem keressük újra a modális sorakciót és nem klónozzuk
ehhez a műveleteket. Más adminlisták nem változnak. A lapméret továbbra is 100,
a lapozási lehetőségek, az oszlopnézetek, a szűrők, a kijelölés és az export
változatlanok. Nem gyorsítótárazzuk a felhasználóhoz kötött HTML-t vagy a
jogosultságokat.

2026-12-17-i csak olvasó próba, 862 rendelés / 309882 tétel mellett, 100 sorral:
az új linkek külön diagnosztikai folyamatban, szerverre telepítés nélkül futottak.
Mindkét változat 83 SQL-lekérdezést végzett, az új 200 navigációs linket mutatott.
A teljes HTML 3649457-ről 3480457 bájtra csökkent. A PHP processzorideje az aktuális
régi változattal 2543 ms, az újjal 2081 ms volt (kb. 18%-kal kevesebb). A teljes
előállítás 2728 / 2641 ms volt; ezek parancssori kernelmérések, nem böngészős idők.
A korábban látott 25 másodperces runqueue-várakozás egyik friss próbában sem
jelentkezett, ezért annak megszűnését nem tulajdonítjuk ennek a módosításnak.
