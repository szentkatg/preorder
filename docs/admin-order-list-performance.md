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
