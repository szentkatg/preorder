# Árlistaválasztás a kijelölt rendelések összesítőjén

A `partner.orders.summary` oldalon árlistaválasztó jelenik meg, ha a bejelentkezett
felhasználó által elérhető, aktív partnerek aktív címeihez legalább két különböző,
aktív nagyker/disztribútor árlista tartozik, aktív pénznemmel. Egy cím vagy egy
árlista többszöri hozzárendelése nem növeli a választékot. Címfelhasználónál csak
a saját engedélyezett címek, képviselőnél a tényleges partnerkör, címenkénti külön
csatolásnál kizárólag a csatolt cím árlistája számít. Kisker/outlet és idegen vagy
inaktív címhez tartozó árlista nem választható.

Alapértelmezésben megmarad a korábbi működés: az első (azonosító szerint rendezett)
összesített rendelés árlistája és a hozzá rendelt kisker árlista szerepel. Ezt a
kódot a felület kiírja; különböző eredeti árlisták összevonását nem nevezzük
„rendelés szerinti áraknak”. Másik árlista kiválasztásakor minden összesített tétel
az új árlista aktuális, kiválasztott szezonbeli árát és pénznemét kapja; a kisker
árak a hozzá kapcsolt kisker árlistából jönnek. Nem árfolyam-átszámítás történik.
Mennyiségek és gyűjtőkezelés nem változnak. A visszaállító alapértelmezett opció
az eredeti összesítési árlistára vált vissza.

A változtatás csak megjelenítés és az innen letöltött Excel árazási kontextusa:
nem írja a rendelés árlistáját, pénznemét vagy mentett tételárait. A nem ebből az
oldalból hívott összesítő Excel-exportok alapértelmezése változatlan. Az export
gomb árlistaváltás közben letiltott. A szerver frissen ellenőrzi a fiók aktív
állapotát, az összes kijelölt rendelés hozzáférését és az árlista-jogosultságot;
nyitott oldal mellett visszavont hozzáférés esetén új kérés/export nem szolgál ki
adatot. A kijelölt rendelések és a számított árlista-/pénznemállapot böngészőből
nem írhatók felül. A mátrix újraárazása egyetlen szezon/árlista árlekérdezést használ,
nem termékenként indít külön lekérdezést.

Az összesítő tetején a „Vissza a rendelésekhez” gomb a rendeléslista fülre visz.
A régi katalógusválasztó nézetben ugyanez a visszalépés elérhető. A többi
„Katalóguscsoportok” felirat tényleges csoportlista címe vagy csoporton belüli
navigáció, nem a rendelésekhez visszavezető hivatkozás. Nincs új adatbázismigráció.
