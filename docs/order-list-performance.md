# Rendeléslista összesítésének gyorsítása

## Számítás

A `SalesRepOrderSummaryService` egy csoportosított SQL-lekérdezésben adja vissza
a rendelésenkénti darabszámot, aktuális nagyker- és párosított kiskerértéket.
Nem tölti PHP-ba az összes rendelési tételt. A gyűjtő szorzója külön, előre
összesített allekérdezésből jön, így több komponens nem sokszorozza meg az árat.
A darabszám továbbra is a gyűjtő tényleges tartalma; a gyűjtő ERP-exportja nem változik.
A hiányzó ár nulla, a hiányzó árfolyam 1; az üres rendelések megmaradnak a listában.

A rendelőlaptípus és rendeléstípus neve típusonként egyszer fordul le, nem minden
rendeléshez újra. A felület, a szűrők, a kijelölés és a lapozás nélküli megjelenítés
változatlan marad. A HTML mérete emiatt továbbra is a teljes lista méretétől függ.

## Gyorsítótár és frissesség

A lista első megnyitása is felhasználja az érvényes gyorsítótárat. A kulcs tartalmazza
a felhasználót, szezont, felületi és feloldott fordítási nyelvet, az aktuálisan
elérhető rendelések azonosítóit. Az adatrevízió az érték része: változáskor ugyanaz
a bejegyzés íródik felül, nem gyűlnek új nagy cache-fájlok minden mentés után.
A jogosultságellenőrzés és az
elérhető rendeléslista minden kérésnél újra lefut; cache-találat nem bővít hozzáférést.
Lejáratkor az összesítés újraépül, nem tűnik el a lista. A lejárat 5 perc.

Az `OrderSummaryCacheVersion` az alkalmazás adatbázis-írási eseményeit figyeli,
így a query-builderes tömeges frissítés/upsert is érvénytelenít, nem csak az
Eloquent-mentés. Érintett adatok: rendelések/tételek, SKU-k/gyűjtők,
árlisták/árak/árfolyamok/pénznemek, partnerek/címek, szezonok/márkák,
rendelőlap- és rendeléstípusok, fordítások/nyelvek, termékek/színek.

Tranzakciós import csak commit után cserél közös revíziót; saját nem commitolt
adatai csak folyamaton belüli memóriacache-be kerülhetnek. Rollback és savepoint visszagörgetése nem
tehet nem commitolt eredményt másik felhasználó számára elérhetővé. Autocommit
írás azonnal új revíziót kap. A cache/session táblák írása nem érvénytelenít.

Közvetlenül, az alkalmazáson kívül futtatott SQL-t ez az eseményfigyelés nem lát:
ilyen karbantartás után cache-törlés szükséges (egyébként legfeljebb az 5 perces
lejáratig maradhat régi adat). Nincs adatbázis-migráció vagy üzleti adatátalakítás.

## Mérés

Az alkalmazásnapló `SummaryService: SQL order aggregation` eseménye megadja
a rendelések és az SQL-ből visszakapott összesítő sorok számát, valamint az időt.
A `SummaryService: TOTAL` a teljes hideg számítás ideje. Meleg cache-találatkor
nem indul új összesítési lekérdezés.

2026-12-16-i, elkülönített, csak olvasó éles összehasonlítás: S27, 759 rendelés,
306 879 tételsor. Régi számítás: 22,80 s / 3040 lekérdezés; új, hideg számítás:
3,39 s / 10 lekérdezés. Mind a 759 rendelés minden visszaadott mezője egyezett
(lebegőpontos értékeknél legfeljebb 0,00001 abszolút vagy 1e-12 relatív tolerancia).
Ez az összesítés mérése, nem a teljes böngészős oldalbetöltésé; az új kód a méréskor
nem volt telepítve, üzleti adatírás és ERP-kérés nem történt.
