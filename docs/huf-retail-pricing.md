# Kisker, nagyker és disztribútori árkalkuláció

## Outlet újraszámítás és végleges ár (2026-12-08)

Megváltozott forrásár, kedvezményparaméter vagy kerekítés után a nem manuális
outletárnál az **új kalkulált ár lesz a végleges**. A korábbi megtartott ár és
jóváhagyás törlődik, a státusz **Kalkulált ár**: új jóváhagyás szükséges.
A tényleges outletkedvezmény így már az új végleges árból számolódik.
Ez a korábban megtartott, nem kézi outletárakat is helyreállítja a következő
újraszámításkor. Változatlan, aktuális kalkuláció ismételt futtatása nem vonja
vissza a jóváhagyást. A kerekítés változása akkor is új jóváhagyást igényel,
ha a kerekített összeg végül nem változik.

A **manuális outletár megmarad**; megváltozott kalkuláció esetén felülvizsgálandó
lesz, és a tényleges kedvezménye továbbra is ebből a kézi végleges árból jön.
A minimumkedvezmény ellenőrzése és a hibás kalkulációk kihagyása nem változik.
Az újraszámítás megerősítése és eredményüzenete külön jelzi a nem kézi árak
alkalmazását, az új jóváhagyás szükségességét és a megtartott manuális árakat.

A szabály kizárólag az outlet ártípusra vonatkozik: a normál kisker-, nagyker-
és disztribútori árak jóváhagyásvédelme megmarad. Publikált árlistát nem ír át.
Az éles adatok nem módosulnak a kód elkészítésétől/telepítésétől: az új szabály
csak a felhasználó által indított újraszámításkor lép életbe. Nincs migráció.

A HUF és devizás kisker oldalon külön **Outlet árak visszaállítása kalkuláltra**
gomb is van. Megerősítés után csak a kiválasztott árprojekt/aktuális pénznem
konfigurált outlet ársorait érinti: a kézi és megtartott árakat, valamint a
jóváhagyást törli. A már meglévő kalkulált érték lesz a végleges, új jóváhagyás
szükséges. Ez nem újraszámítás: az elavult/hiányzó kalkulációt indoklással
kihagyja. A többi ártípus, másik pénznem/projekt és a publikált árlisták nem
változnak. Lezárt projektben, módosítási jog nélkül vagy konfigurált outlet
hiányában a gomb nem használható. Az eredmény külön összesíti a visszaállított,
már eleve kalkulált és kihagyott sorokat.

## Szorzóeltérések színe a teljes áráttekintésben (2026-12-08)

A **Teljes áráttekintés** a végleges HUF kisker szorzót (ár / bekerülési érték),
a devizás normál kisker **Végleges országszorzó** értékét és a nagyker
**Bruttó kisker / ár** szorzóját az adott árlista mentett kalkulációs
szorzóparaméterével hasonlítja össze. Nem a kerekített kalkulált árhoz mérjük:
már önmagában a kerekítés is okozhat eltérést, manuális ár nélkül.

- **Piros, lefelé nyíl:** a végleges szorzó kisebb a paraméternél.
- **Zöld, felfelé nyíl:** a végleges szorzó nagyobb a paraméternél.
- Egyezés, hiányzó adat vagy nem pozitív paraméter esetén nincs jelölés.

Az összehasonlítás hat tizedesre történik, a paraméter tárolási pontosságán,
függetlenül a felhasználó által beállított megjelenítési tizedesjegyektől.
A tooltip mutatja a végleges értéket és a mentett paramétert. A kézi és
megtartott jóváhagyott árak hatása is megjelenik; a paraméter oszlopát nem kell
bekapcsolni ehhez. Több árprojektnél minden sor saját paraméterét használjuk.

Az Excel-exportban ugyanezek a szorzócellák piros/zöld betűszínnel szerepelnek,
számként, a látható oszlopok sorrendjével és tizedesformátumával. A nyíl nem
kerül a számcellába. Más mezők és más adminlisták színezése nem változik.
A színképzés nem kér újra rekordokat, az export nem futtat külön színező SQL-t.
Nincs újraszámítás, publikáltár-változás, migráció vagy frontendbuild.

A teljes áttekintés minden **Végleges [pénznem]** eladásiár-oszlopa halvány
borostyánsárga hátteret kap, a fejlécben és a sorokban egyaránt. Sötét témában
sötétebb árnyalat őrzi meg az olvashatóságot. Ez a kisker, nagyker, disztribútor
és outlet végleges árait jelöli, nem a kalkulált vagy bekerülésiár-oszlopot.
Az Excelben is megmarad a háttér, az üres áraknál is; a szorzók piros/zöld
betűszínét és az értékek számformátumát nem írja felül.

## Katalógus szerinti sorrendoszlopok

Minden termékszintű árképzési listában szerepel a **Katalóguscsoport sorrend**
(`products.catalog_group_sort`) és a **Katalógus sorrend** (`products.catalog_sort`).
A terméktörzs aktuális értékeit mutatják, egész számként. Mindkét oszlop
kereshető, számszerűen rendezhető, ki-/bekapcsolható, áthelyezhető és
átméretezhető. Bekapcsolt állapotban a lista Excel-exportjába is bekerülnek.
Ez a teljes áttekintésre és az árprojekt árkalkulációs soraira is érvényes.

## Keresés és átlagfrissítés (2026-12-02)

A keresőbe írt érték csak Enterre vagy a mező elhagyására érvényesül.
A kijelölést figyelő átlagfrissítés nem iratkozik fel a keresőmezők
gépelés közbeni változásaira, korábbról megőrzött szűrés esetén sem.
Ez közös javítás minden, háromféle fejlécátlagot megjelenítő árképzési listában.
A böngészős regressziós teszt megőrzött főcsoportkód-kereséssel ellenőrzi
a nulla gépelési kérést, az egyszeri Enter/mezőelhagyás kérést és a kijelölt átlag frissülését.

## Cél beszerzési ár és háromféle fejlécátlag

- A cél beszerzési ár a végleges kiskerárból számolódik (manuális, majd megtartott,
  végül kalkulált ár). Kézi átírás nélkül is csökkentett célárat jelez, ha a kerekítés
  miatt a tényleges szorzó kisebb a kalkulációs szorzónál. A HUF kiskeráras listában,
  a részletezésben és a teljes áráttekintésben ugyanaz a szabály érvényesül.
- Képlet: `eredeti beszerzési ár × végleges kiskerár / (bekerülési érték × elvárt szorzó)`.
  Az eredeti beszerzési árnál soha nem magasabb, és a beszerzési ár pénznemében,
  négy tizedesre lefelé kerekített érték. A lealkudandó ár továbbra is piros.
- Minden eddigi fejlécátlag helyén három, két tizedesre kijelzett mutató szerepel:
  **kék Teljes**, **zöld Szűrt**, **lila Kijelölt**. Mindhárom az osztandók
  összegének és az osztók összegének hányadosa, nem a sorszorzók számtani átlaga.
- A Teljes az aktuális árprojekt/pénznem tételeit veszi alapul, megtartva a
  kiválasztott árlistát is. A termék-, státusz- és keresési szűkítéseket nem veszi
  figyelembe. A Szűrt a teljes találati halmazt, a Kijelölt ennek kijelölt sorait
  számolja, lapozástól függetlenül. Kijelölés hiányában a Kijelölt értéke „-”.
- A HUF és devizás kisker, nagyker és disztribútori listák szorzóinál egyaránt
  elérhető. A devizás bekerülési szorzó a mentett árfolyamot és HUF bekerülési
  alapot, a nettó/nettó mutató a felhasználó ÁFA-beállítását használja.
- A kijelölés változása csak a fejlécátlagokat kéri le, a teljes táblázatot nem
  rendereli újra. Az átlagkérés nem módosítja a tömeges művelet kijelölését;
  későn visszaérő válasz másik szűrés/projekt fejlécét nem írhatja felül.

## Manuális HUF kisker árak vágólapról (2026-11-23)

A HUF kisker árak fejlécében a **Manuális árak vágólapról** művelet
a kiválasztott, nem lezárt árprojekthez használható, ársor-módosítási joggal.
Válaszd ki a már kiszámított HUF kisker árlistát (egyetlen lehetőségnél
előre kitöltjük), majd Excelből a modellkód és ár oszlopot Ctrl+V-vel
illeszd a szövegmezőbe. A fejléc opcionális, legfeljebb 2000 adatsor adható meg.
Például a `B10024-W27` + `12 990,50` sor a `B10024W27` modellhez kerül.
Pont vagy vessző tizedesjel, szóközös ezres tagolás és Ft/HUF utótag elfogadott.

A modellkódok összehasonlításakor a szóközöket és kötőjeleket eltávolítjuk,
a kis-/nagybetű nem számít. A kiválasztott projekt/árlista összes meglévő
HUF kisker kalkulációjára dolgozunk, nem csak az aktuális lapra vagy szűrésre.
Más projekthez, árlistához vagy ártípushoz nem írunk árat. Új kalkulációs sor
nem keletkezik; több színszintű ársornál egyenként vizsgáljuk az áregyezést.

- Ha a beillesztett ár a kalkulált és a végleges árral is egyezik, a sor
  és a jóváhagyása változatlan marad.
- Ha a beillesztett ár csak a kalkulálttal egyezik, de a végleges ettől eltér,
  a régi manuális és megtartott árat töröljük. A kalkulált lesz a végleges,
  üres manuális mezővel; a sor „Kalkulált ár” státuszba kerül, a korábbi
  jóváhagyás megszűnik, új jóváhagyás szükséges. A függő árak felülvizsgálandók.
  Például 269,99 kalkulált és 299,99 megtartott ár mellett a 269,99 beillesztése
  ténylegesen 269,99-re állítja a végleges árat. Elavult kalkulációt itt is előbb
  újra kell számítani; nem töröljük az árát az ellenőrzés megkerülésével.
- A már azonos manuális ár újbóli beillesztése nem vonja vissza a jóváhagyást.
- Az eltérő manuális ár a szokásos kézi módosítási folyamaton keresztül mentődik:
  új jóváhagyás szükséges, a függő árak felülvizsgálandók. Az elavult kalkulációt
  előbb újra kell számítani. Egy modell színsorai együtt kerülnek mentésre,
  részleges modellfrissítés nem történik.
- Dupla vágólapkód, tisztítás utáni többértelmű találat, hibás ár, nem talált
  modell vagy hiányzó kalkuláció esetén az érintett sor kimarad, indoklással.

A végén automatikus, görgethető eredményablak mutatja az eredeti vágólapsor
számát, a beillesztett/tisztított kódot, az árat, a kalkulált árat és az eredményt.
A kalkulált árra visszaállított ársorok a módosított sorok részhalmaza; számukat
az összesítés és a sor üzenete is külön jelzi, nem kihagyott sorként jelennek meg.
A teljes jelentés felhasználóhoz és laphoz kötött, egyórás cache-ben van;
nem növeli minden további Livewire-kérés méretét. A táblázatból csak a módosult
cellák és fejlécátlagok frissülnek, a sorrend, szűrés és oszlopbeállítás megmarad.
A publikált árak nem módosulnak. Nincs migráció, új jogosultság vagy frontendbuild.

### Devizás manuális árak vágólapról (2026-12-04)

A **Devizás kisker árak** oldalon is elérhető a **Manuális árak vágólapról**
művelet. Először válaszd ki a pénznemet (EUR, CZK, RON vagy PLN), majd a
felugró ablakban az adott pénznemhez tartozó kisker árlistát. Egyetlen
lehetőségnél az árlista előre ki van töltve; több azonos pénznemű árlistánál
kötelező választani. Csak az aktuális árprojektben már kiszámított, aktív
kisker árlisták választhatók, outlet árlista nem.

Excelből két oszlopot másolj: **modellkód és manuális ár**. Az ár a kiválasztott
árlista pénznemében értendő, nincs átváltás. Például EUR-nál
`B10024-W27` + `29,95` vagy `29.95 EUR`. A pénznemnek megfelelő jelölés
is elfogadott: EUR/€, CZK/Kč, RON/lei, PLN/zł. Más pénznem utótagja hibás
sorként szerepel; eltérő pénznemet megnevező fejléc esetén a teljes betöltés
elutasításra kerül. Pénznemjelölés nélküli szám mindig a választott pénznem.

A HUF-os beolvasás összes egyéb szabálya érvényes: kódtisztítás,
kalkulált és végleges árral is egyező sorok kihagyása, csak a kalkulálttal egyező
ár beillesztésekor az eltérő régi kézi/megtartott ár törlése, változatlan manuális
ár jóváhagyásának megőrzése, hibás és nem talált sorok részletes listázása. Az eredményablakban
az árlista és a pénznem is látható. Más projekt, pénznem, HUF-forrássor vagy
azonos pénznemű másik árlista nem módosul. A függő nagyker/outlet árakat
felülvizsgálatra jelöljük, de nem írjuk át és nem hagyjuk jóvá automatikusan.
A táblázat szűrése, rendezése és oszlopbeállításai megmaradnak.

Technikailag a közös `RetailClipboardImportService` és `HasRetailClipboardImport`
végzi a feldolgozást. A HUF-os szolgáltatás és művelet eredeti neve, háromparaméteres
API-ja kompatibilis marad, és a HUF-művelet a devizás oldalon továbbra sem hívható.
Nincs új jogosultság, migráció vagy frontendbuild.

### Cseh outlet a devizás kisker listában (2026-12-07)

A **Devizás kisker árak** oldalon a **CZK** pénznemet kiválasztva az aktív,
az árprojekthez outletkedvezménnyel konfigurált **Outlet_CZ** árlista is
megjelenik, ugyanúgy, mint a HUF oldalon: minimum és tényleges kedvezmény,
kalkulált, manuális és végleges ár, felülvizsgálati jelző és státusz.
Az outlet a kapcsolt cseh kiskerárból számolódik, az összegek CZK-ban értendők.
Elérhető az újraszámítás, kézi szerkesztés, önálló és kiskerrel közös jóváhagyás,
oszlopkeresés, rendezés, tizedesbeállítás és számszerű Excel-export is.

A pénznemváltás és a megjegyzett CZK pénznem visszatöltése a táblázat
oszlopkezelőjét is frissíti, így az outletoszlopok azonnal látszanak, a saját
elrejtési és sorrendbeállítások megmaradnak. EUR/PLN/RON nézetben a cseh
outlet nem jelenik meg; ott csak az adott pénznemhez konfigurált outlet lenne
elérhető. A HUF outlet nem módosul a CZK műveletektől. Nincs migráció vagy build.

## Értékkel súlyozott szorzóátlagok (2026-10-16)

Az összes árképzési fejlécátlag a korábbi számtani átlag helyett az
**osztandók összege / osztók összege** képletet használja. Példa:
200/100 és 1200/300 esetén (200 + 1200) / (100 + 300) = **3,50**, nem 3,00.
A korábbi, számtani átlagról szóló fejlesztési feljegyzéseket ez felülírja.

| Fejlécátlag | Osztandó soronként | Osztó soronként |
| --- | --- | --- |
| HUF kisker szorzó | Végleges HUF kisker ár | HUF bekerülési alap |
| Devizás országszorzó | Végleges devizás kisker ár | Mentett, devizára átváltott HUF kisker alap |
| Devizás bekerülési szorzó | Végleges devizás kisker ár × mentett HUF/deviza árfolyam | Kapcsolt HUF kisker sor bekerülési alapja |
| Nagyker szorzó | Bruttó kisker alap | Végleges nettó nagyker ár |
| Nagyker nettó/nettó szorzó | ÁFA alapján nettósított kisker alap | Végleges nettó nagyker ár |
| Disztribútori nettó/nettó szorzó | ÁFA alapján nettósított kisker alap | Kiválasztott árlista végleges nettó disztribútori ára |

A végleges ár sorrendje változatlan: manuális → megtartott → kalkulált.
A nettósítás HUF esetén 27%, EUR esetén a felhasználó mentett ÁFA-beállítása.
A teljes szűrt találati halmaz számít, a lapozástól és a megjelenített sorok
számától függetlenül. Keresés, projekt/pénznem/árlista, archív és oszlopszűrők
egyaránt érvényesek. Hiányzó osztandó vagy nem pozitív/hiányzó osztó esetén
a sort **mindkét** összegből kihagyjuk; hibás árfolyam és hiányzó termék-/ársor
kapcsolat szintén nem növelheti csak az egyik összeget. Üres érvényes halmaznál
nincs átlag, a fejlécben „-” szerepel. A nulla osztandó önmagában érvényes,
ha az adott sor szorzóképlete is megengedi; nulla osztóval soha nem számolunk.

A közös `PricingMultiplierAverage` SQL-ben összesít egyetlen lekérdezéssel,
nem tölti be PHP-ba a teljes táblázatot, és nem módosítja a lista lekérdezését.
A nagyker nettó/nettó súlyozott átlag a közös ÁFA miatt a már kiszámolt
nagyker súlyozott átlag nettósítása, újabb összesítő lekérdezés nélkül.
A soronkénti szorzók, árak, jóváhagyások és Excel-export tartalma változatlan.
A keretes, félkövér, két tizedesjegyes átlagkijelzés megmarad; a magyarázatok
már súlyozott átlagot írnak.

Ellenőrzés: **184 sikeres teszt, 1507 ellenőrzés**. Eltérő súlyok, szűrés,
oldalhatáron túli sorok, hiányzó/nulla osztók, hiányzó osztandók, üres találat,
manuális/megtartott árak, deviza és ÁFA is lefedett. A közös összesítés egy SQL
lekérdezés, a kiinduló listalekérdezés és a mentett adatok változatlanok.

Üzemeltetés: nincs migráció, Composer install, npm build, kézi fájlfeltöltés,
új jogosultság vagy .env módosítás. A fejlesztés önmagában nem telepít a NAS-ra
vagy élesre, és nem ír át árakat.

Git a pricing worktree-ben, csak külön kért kihelyezéshez:

```powershell
git add -- app/Filament/Pages/PricingHufRetailCalculations.php app/Filament/Pages/PricingForeignRetailCalculations.php app/Filament/Pages/PricingWholesaleCalculations.php app/Filament/Pages/PricingDistributorCalculations.php app/Filament/Resources/PricingCalculationRows/Tables/HufRetailCalculationsTable.php app/Filament/Resources/PricingCalculationRows/Tables/WholesaleCalculationsTable.php app/Filament/Resources/PricingCalculationRows/Tables/DistributorColumns.php app/Models/PricingCalculationRow.php app/Services/Pricing/PricingMultiplierAverage.php tests/Feature/PricingMultiplierAverageTest.php tests/Feature/HufRetailCalculationTest.php tests/Feature/ForeignRetailCalculationTest.php tests/Feature/WholesaleCalculationTest.php tests/Feature/DistributorCalculationTest.php docs/huf-retail-pricing.md
git commit -m "Weight all pricing multiplier averages by their denominator values"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

Éles WePanel csak külön kért, éles ágba integrált telepítésnél:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

## Egységes, könnyű árképzési táblák és műveleti menük (2026-10-15)

- A bekerülési érték szállítás%/vám% cellái és az összes árképzési munkalap
  módosítható manuálisár-cellái halványkék hátteret kapnak. Csak a ténylegesen
  módosítható cellák színezettek; archív vagy csak olvasható nézetben nem.
- A HUF/devizás kisker, nagyker és disztribútori oldalon is csak dupla kattintás
  vagy Enter/F2 után jön létre input. Enter/kilépés ment, Esc visszavon, azonos
  értéknél nincs kérés. Pont/vessző elfogadott, a pénzösszegnek pozitívnak kell
  lennie; az üres cella törli a manuális eltérítést, új jóváhagyás nélkül.
- A sor nem interaktív részén dupla kattintás mutatja a megfelelő ártípus
  meglévő részletezését. Checkbox, beviteli mező, link, menügomb és
  oszlopméretező nem nyitja meg véletlenül a részleteket.
- Az új **Műveletek** oszlop egy hárompontos ikont tartalmaz, melynek menüje
  kattintásra, helyben jön létre. HUF kiskernél: Jóváhagyás, Kalkulált ár
  visszaállítása, Előző szezon termékének összekapcsolása, Részletek.
  A többi munkalapon nincs összekapcsolás, annak eredményét a közös termékadat
  alapján továbbra is használják. A menü billentyűzettel is kezelhető,
  Escape/külső kattintás/görgetés/navigáció bezárja, és nem vágja le a táblázat.
- Nincsenek soronként felépített Filament-akciók és állandó szerkesztőmezők.
  A közös oldal-akciók csak tényleges megnyitáskor kérik le a scoped rekordot.
  A műveleti oszlop nem rendezhető/kereshető adatmező és nem kerül az Excelbe;
  az oszlopválasztóban a többi oszlophoz hasonlóan kapcsolható, áthelyezhető.
- Kijelöléssel elérhető a meglévő tömeges jóváhagyás mellett a **Kalkulált ár
  visszaállítása** és a **Kijelölt sorok részletei**. Összekapcsolás nem tömeges.
  Megtekintési joggal, archív módban is kijelölhetők sorok a részletezéshez,
  de az írási műveletek ilyenkor nem engedélyezettek.
- A visszaállítás megtartja a korábbi „kalkulált ár elfogadása” jelentését:
  a manuális/megtartott ár törlődik, és a legutóbbi kalkulált ár **jóváhagyott**
  lesz. Ezt az egyedi és tömeges megerősítő ablak is kiírja. A szolgáltatás
  újraellenőrzi a bemenetek aktualitását; nem számol új árat és nem publikál
  a partnerportál árlistatételeibe.
- Tömeges visszaállításkor a szolgáltatás soronként friss jogosultságot,
  projektállapotot és kalkuláció-aktualitást ellenőriz. Az ismert elutasításokat
  kihagyja, darabszámmal és okkal jelzi; váratlan hibánál a teljes batch
  tranzakciója visszagördül. Disztribútori oldalon kizárólag a kiválasztott
  árlista megfelelő gyermekára módosul, nem a forrás nagykerár.
- Az összekapcsolási művelet szerveroldalon is csak a HUF kisker munkalapon
  engedélyezett, és továbbra is termékmódosítási jogot igényel. A részletezés
  View jogot, az írás Update jogot, megfelelő projektet/pénznemet/ártípust
  igényel. A régi inline frissítési végpont ugyanazt az új, ellenőrzött mentést
  használja; a böngésző által küldött rekordazonosító önmagában nem jogosít.

Ellenőrzés: a valódi Filament HTML-ből készült helyi böngészőpróba ellenőrzi
a színezést, dupla kattintás/Enter/Esc/blur működését, üres értéket, menüopciókat,
modalhívásokat, újrarenderelés utáni szerkesztést és checkbox-elkülönítést.
A böngészőpróbában a hálózati hívások tesztstubot használnak; a valódi szerveroldali
árváltozásokat és jogosultságokat a Laravel regressziós tesztek ellenőrzik.
A célzott regressziós csomag: **221 sikeres teszt, 1738 ellenőrzés**.
A böngészőpróba induláskor 0 soronkénti szerkesztő inputot és 0 Filament
sorműveleti gombot talált, és minden interakciós ellenőrzése sikeres.

Üzemeltetés: **nincs új migráció, Composer install, npm run build, manuális
fájlfeltöltés, .env módosítás vagy új jogosultság**. A JS/CSS Blade-ben van.
A NAS telepítő a szokásos migrációellenőrzést és cache-újraépítést futtatja.

Git és NAS a pricing worktree-ben, csak a feladathoz tartozó fájlok stagingje után:

```powershell
git diff --cached --stat
git commit -m "Use lazy pricing grid editors and lightweight row operation menus"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

Éles WePanel csak külön kért, éles ágba integrált telepítésnél:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

## Bekerülési érték: igény szerinti szerkesztés és részletezés (2026-10-15)

Első kísérleti lépésként **csak a Bekerülési értékek munkafelület** változik:

- A szállítási és vám% alapból egyszerű, jobbra igazított szöveg. Dupla
  kattintásra vagy a cellára fókuszálva Enter/F2-re egyetlen helyi input
  jön létre; az értéket kijelöljük. Megnyitáskor még nincs szerverkérés.
- Enter vagy a mező elhagyása előkészíti a módosítást; Esc visszavonja.
  Azonos értéknél nem küldünk felesleges kérést. Pont és vessző elfogadott,
  negatív/üres/nem véges, illetve a tárolható 9999,9999 fölötti százalék nem.
  A beviteli mező a művelet után eltűnik, nem tartunk fenn rejtett inputot
  minden sorhoz. A megjelenített százalék tizedeselválasztója vessző.
- Megmarad a meglévő szűkítésválasztó, az érintett sorok száma, valamint a
  **Mentés és újraszámítás** és **Mégse** lépés. A cellából kilépve még nem
  írunk paramétert; adatbázis-módosítás csak külön megerősítés után történik.
- Nincs soronkénti Szállítás/Vám paramétergomb, Szerkesztés vagy Részletek gomb,
  és az ezekhez tartozó akciók sincsenek felépítve a tábla háttér-regiszterében.
- A sor nem szerkeszthető részén dupla kattintás nyitja a korábbi táblázatos
  részletező modalt. A fókuszálható soron Enter/F2 is működik. Szerkesztés
  közben az input dupla kattintása nem nyit részleteket. Checkbox, link,
  gomb, legördülő és az oszlopméretező nem indít részletező hívást.
- A részletező egyetlen lusta oldal-akció; csak megnyitásakor tölt adatot.
  A szerver minden hívásnál vizsgálja az oldaljogot, a rekord View jogát,
  a választott projektet/archív állapotot és a cost típust. Közvetlenül
  meghamisított modalhívással sem lehet más projekt vagy más árszint sorát elérni.
- Read-only/archív módban a százalék szövegként megtekinthető, nem szerkeszthető.
  A módosítás előkészítése és megerősítése továbbra is friss szerveroldali
  költség-/projekt-/paraméter-jogosultságellenőrzést végez.

Az általános **Árkalkulációs sorok** resource, valamint a HUF/devizás kisker,
nagyker és disztribútori munkalapok gombjai/beviteli mezői nem változnak.
A szűrés, rendezés, számtípusú Excel-export, személyes oszlopok/szélességek,
fejléctördelés és a tömeges kijelölési műveletek megmaradnak.

### Helyi mérés és böngészős ellenőrzés

27 azonos tesztsorral, azonos látható oszlopokkal (mindkét százalékos oszlop
bekapcsolva), váltott sorrendben renderelt régi és új munkalap összehasonlítása:

- Egy futásban régi: **638–671 ms**, új: **236–248 ms** (kb. 2,7-szer gyorsabb).
- Másik futásban régi: 966–973 ms, új: 329–371 ms; a futási környezet ingadozik.
- Komponens-HTML: **1161809 → 789954 bájt**, kb. **32% csökkenés**.

Ez helyi Livewire render-összehasonlítás, **nem NAS HTTP-válaszidő-mérés**,
és nem ígéret az összes menüváltás ugyanilyen gyorsulására. Nem csökkentettük
a látható sorok vagy oszlopok számát a két összehasonlított változat között.

A tesztadatból generált valódi Filament HTML helyi headless böngészőpróbája
induláskor 0 szerkesztő inputot és 0 sorműveleti gombot talált. Ellenőrizve:
dupla kattintásra input/fókusz, megnyitáskor 0 szerverkérés, Esc-visszavonás,
Enter/blur egyszeri kérés, input dupla kattintásának elhatárolása, checkbox
kihagyása, sor-részletezés és billentyűzetes szerkesztés. A klienshívásokat
ebben a helyi böngészőpróbában tesztstub fogta; a valódi PHP-végpontokat,
jogosultságokat, scope-megerősítést és exportot külön Laravel-tesztek ellenőrzik.
A kapcsolódó regressziós csomag eredménye: **152 sikeres teszt, 1249 ellenőrzés**.

**Nincs új migráció, Composer install, npm build, kézi fájlfeltöltés, új
szerepkörjog vagy .env módosítás.** Az új JS/CSS Blade-nézetben van.
A kísérleti fejlesztés önmagában nem futtat kalkulációt, és nem módosít NAS-adatot.

Git/NAS, csak külön telepítési kéréskor a pricing worktree-ben:

```powershell
git add -- app/Filament/Pages/PricingCostCalculations.php app/Filament/Resources/PricingCalculationRows/Tables/PricingCalculationRowsTable.php resources/views/filament/pages/pricing-cost-calculations.blade.php resources/views/filament/pricing/cost-grid-interactions.blade.php tests/Feature/PricingCostDoubleClickTest.php tests/Feature/PricingAuthorizationTest.php tests/Feature/PricingDecimalPreferencesTest.php tests/Feature/PricingProjectContextTest.php docs/huf-retail-pricing.md
git commit -m "Render cost grid editors and details only on double click"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

WePanel csak külön engedéllyel, éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

## Betöltésjelző javítása és NAS-válaszidő vizsgálata (2026-10-15)

A fejléctördelés SVG-szabálya túl tág volt: `display: inline-block` megjelenítést
adott a Livewire alapból rejtett betöltésjelzőinek is. Most csak a
`svg:not(.fi-loading-indicator)` rendezési ikonokra érvényes. Nem használunk
globális spinner-elrejtést: nyugalomban rejtett marad, betöltés közben a Livewire
továbbra is megjelenítheti, majd újra elrejtheti. A fejléc tördelése megmarad.

Ellenőrzés: 3 payload-/regressziós teszt, 23 assertion sikeres. A tényleges
Filament-nézet és Livewire alapstílusok helyi böngészős próbájában a nagyker
fejléc 3, a disztribútori 4 betöltésjelzőjéből nyugalomban **0 látható**;
az inline megjelenítés/elrejtés működik, és a 110 px-es fejlécek tovább törnek.

### A lassú menüváltás mérése — nem teljesítményjavítás

A kapott HAR egyetlen normál GET-et tartalmaz a bekerülési oldalra:
teljes kérés **4863 ms**, első bájtig várakozás **4673 ms**, fogadás **190 ms**.
A gzip jelen van; ebből nem vezethető le, hogy az összes menü ugyanilyen lassú.
A HAR szöveges törzsében 528046 NUL karakteres sérült rész található, ezért
ennek DOM-/sorszámlálására nem támaszkodtunk. A méret/meta és időzítési adatok
mellett a NAS-on külön reprodukáltuk a választ.

A NAS-on, a meglévő super_admin nevében, a már futó CLI Laravelből indított
HTTP-kernel renderpróba 200-as választ adott. A teljes DB-tranzakció minden
próba végén visszagörgetődött; nincs telepített profiler, nem változtattunk
szerepkört, árat vagy konfigurációt. A teljes hálózati kérés és a CLI renderpróba
nem azonos mérés, de az ~5 másodperc itt is reprodukálható:

- Alapválasz: **5094 ms**, **29 SQL**, összes SQL-idő **17,7 ms**,
  **1314478 bájt HTML**. További próbákban 14–15 ms SQL-idő mellett is 4,7–5,6 s.
- A Blade motor ideiglenes burkolásával: a Filament táblázat kb. **4651 ms saját**
  és **4706 ms inkluzív** renderidő; az oldalsáv kb. 153 ms saját idő.
- 27 tényleges táblázatsorhoz a szállítási és vám beviteli cella előállítása
  külön mérésben összesen kb. **713 ms** volt.
- Csak a mérőfolyamatban, soronkénti műveletek nélkül: **1317 ms**;
  műveletek és szerkeszthető cellák nélkül: **391 ms**.
  Ez izolációs próba, nem az eltérő funkciójú oldalra ígért gyorsulás.
- A lekérdezésben a limit-paraméteres próbák során is 100 maradt a tényleges
  SQL-limit; ezekből nem állítunk lapméret szerinti gyorsulást.

Következtetés: a vizsgált oldal fő szűk keresztmetszete a Filament soronkénti
műveleteinek és szerkeszthető celláinak PHP/HTML-előállítása, nem a MySQL ideje
vagy a 190 ms-os letöltés. A mért futtatókörnyezetben OPcache betöltve,
`opcache.enable=1`, CLI-re `enable_cli=0`, Xdebug nincs; ebből nem állítunk
FPM OPcache-hibát. A következő külön fejlesztési lépés a soronként ismétlődő
akció-/jogosultság-/sémaépítés és cella-renderelés optimalizálása lehet, a
funkciók és szerveroldali engedélyezés megőrzésével. Ezt most nem implementáltuk.

**Csak az ikonjavítás kerül ki:** nincs új migráció, Composer install, npm
build, kézi feltöltés, .env vagy szerverkonfiguráció-módosítás.

```powershell
git add -- resources/views/filament/pages/pricing-cost-calculations.blade.php tests/Feature/PricingPayloadPerformanceTest.php docs/huf-retail-pricing.md
git commit -m "Preserve Livewire loading visibility in wrapped pricing headers"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

WePanel csak külön engedéllyel, éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

## Külön nagyker és disztribútori menü, tördelhető fejlécek (2026-10-15)

Ez a lépés felváltja a lentebb dokumentált, korábbi összevont EUR munkalapot:

- **Árképzés → Nagyker árak**: HUF/EUR, csak nagyker szerkesztés,
  újraszámítás, jóváhagyás és nagyker oszlopok. Nem szűkíti disztribútori
  választás a nagyker sorokat; disztribútori művelet vagy oszlop nincs itt.
- **Árképzés → Disztribútori árak** (`/admin/pricing-distributor-calculations`):
  külön EUR munkalap, saját árlistaválasztóval, oszlopokkal, egyedi/tömeges
  jóváhagyással és újraszámítással. A forrás nettó nagyker ár csak olvasható;
  a nagyker szerkesztés/jóváhagyás a háttérben hívható akciók között sem szerepel.
  Még ki nem számolt disztribútori tételeknél is látszhat a nagyker forrássor.
  Több célárlistánál választásig nem listázunk összekevert tételeket.

A számítási képletek, tárolt kalkulációk, jóváhagyások és a partnerportál
publikált árai nem változnak. A disztribútori tizedesek és szélességek az első
megnyitáskor átvehetők a régi közös beállításból, utána a két oldal beállításai
külön tárolódnak. A személyes EUR ÁFA-összehasonlítás közös marad; változtatása
nem írja át a másik oldal pénznem-/árlistaválasztását.

A bekerülési, HUF kisker, devizás kisker, nagyker és disztribútori oldalak
közös átméretezhető táblázatában a fejléc normál szóközöknél több sorra törik,
szükség esetén egy hosszú szó is törhető. A rendezhető címke és a rendezési
ikon is az oszlop szélességén belül marad. A fejléc magassága automatikus,
a tördelés nem növeli vissza a mentett oszlopszélességet. A soradatok továbbra
is kompaktak, egysorosak; az átméretezés és a vízszintes görgetés megmarad.

Ellenőrzés: **96 kapcsolódó teszt, 813 assertion sikeres** (nagyker,
disztribútor, önálló oldaljogok, tizedesek, projektkontextus, jogosultságok és
payload-regresszió). Mind az öt valódi Filament-nézetből készült helyi
böngészős ellenőrzés: 110 px-es oszlopoknál a hosszabb fejlécek több sorra
törtek; a nagyker és disztribútori képernyőképet külön is ellenőriztük.

**Nincs új adatbázis-migráció, Composer install, npm build, kézi feltöltés
vagy .env módosítás.** Új oldaljog: **View:PricingDistributorCalculations**.
A super_admin automatikusan eléri; más szerepkörnek ezt külön kell megadni
az Oldalak fülön. A nagyker oldaljog önmagában már nem ad disztribútori
hozzáférést. A kalkulációs sorok/projekt szokásos ViewAny/View/Update/Create
jogai továbbra is szükségesek. Shield- és policy-újragenerálás nem kell.

Git/NAS a pricing worktree-ben:

```powershell
git add -- app/Filament/Pages/PricingWholesaleCalculations.php app/Filament/Pages/PricingDistributorCalculations.php app/Filament/Resources/PricingCalculationRows/Tables/WholesaleCalculationsTable.php app/Filament/Resources/PricingCalculationRows/Tables/DistributorCalculationsTable.php app/Filament/Support/Concerns/HasPricingVatComparison.php resources/views/filament/pages/pricing-cost-calculations.blade.php tests/Feature/DistributorCalculationTest.php docs/huf-retail-pricing.md
git commit -m "Separate distributor pricing workspace and wrap resizable pricing headers"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

WePanel csak külön engedéllyel, az éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

## Kalkulációs hibanapló szűrése és törlése (2026-10-15)

Az **Árképzés → Árkalkulációs hibák** oldal alapból minden ártípust mutat,
nincs automatikus Bekerülési érték szűrés. A kézi ártípusválasztóban a
bekerülési, kisker-, nagyker- és disztribútori típus is elérhető, és külön
Ártípus oszlop azonosítja a sorokat. A legfrissebb bejegyzések maradnak elöl.

A soronkénti **Törlés**, illetve kijelölés után a **Kijelölt hibák törlése**
művelet megerősítést kér. Csak a kiválasztott hibanapló-bejegyzéseket törli,
véglegesen; kalkulációt, árat, árprojektet nem módosít. Ez nem hibajavítás,
a következő hibás kalkuláció újra létrehozhat naplóbejegyzést.

A meglévő jogosultságok érvényesek: egyedi törléshez
`Delete:PricingCalculationError`, tömegeshez `DeleteAny:PricingCalculationError`.
A megtekintési jog önmagában egyik törlést sem engedi; az egyedi és tömeges
jog egymástól független. Nem kell policy- vagy Shield-újragenerálás.

Ellenőrzés: **19 célzott teszt, 181 assertion sikeres** (hibalista és árképzési
jogosultságok). Lefedett: minden ártípus alapból látható és kézzel szűrhető,
egyedi/tömeges megerősítés, csak a kijelölt napló törlése, kalkulált/manuális
árak megőrzése, csak olvasó felhasználó elutasítása közvetlen akcióhívásnál is.

**Nincs új migráció, Composer install, npm build, kézi feltöltés vagy .env
módosítás.** Szükség esetén a nem super_admin szerepkörnek a fenti törlési
jogokat kell megadni. A fejlesztés önmagában nem töröl meglévő NAS-adatokat.

Git/NAS, csak külön telepítési kéréskor (az előző, külön megőrzött
disztribútori javítás fájljait ez a szűk staginglista nem tartalmazza):

```powershell
git add -- app/Filament/Resources/PricingCalculationErrors/Tables/PricingCalculationErrorsTable.php tests/Feature/PricingCalculationErrorsTest.php docs/huf-retail-pricing.md
git commit -m "Show all pricing errors and allow authorized individual and bulk deletion"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

A NAS-telepítő tiszta, commitolt munkafát vár: az előző disztribútori
javítást is rendezni kell a telepítés előtt, kihagyásával nem indul a deploy.
A két fejlesztés közös dokumentációs fájlban szerepel.
WePanel csak külön jóváhagyás és az éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

## Disztribútori kisker kapcsolat megőrzése (2026-10-15)

Javítás: disztribútori típus mentésekor a modell többé nem törli a
`retail_price_list_id` mezőt. A **Kapcsolt kisker árlista** a nagyker és
disztribútori típusnál egyaránt látható/szerkeszthető; e két típus közötti
váltáskor a meglévő érték megmarad. Ez a partnerportál, megosztott rendelőlap,
összesítők és Excel-exportok kisker árának önálló megjelenítési kapcsolata.
A `source_wholesale_price_list_id` ettől független, csak a disztribútori
kalkuláció nettó nagyker forrása. Nem vezetjük le és nem cseréljük ki
automatikusan a megjelenítési kisker kapcsolatot a nagyker forrásból.

Ellenőrzés: **57 célzott teszt, 354 assertion sikeres** (disztribútor, nagyker,
árlistatörzs/szezon). A típusváltás előtti és utáni partneroldali termékadatok,
megosztott mód, rendelőlap- és összesítő Excel-adattömbök megegyeznek;
a publikált árlistatételek kalkuláció után is változatlanok. Külön teszt
ellenőrzi, hogy eltérő megjelenítési kisker lista mellett is a kapcsolt nagyker
nettó ára a disztribútori alap, saját nagyker szorzó nélkül.

Az árlistafej-import mindkét kapcsolatot kezeli, előrehivatkozással is.
A hiányzó `retail_price_list_code` oszlop nem törli a meglévő kapcsolatot;
a jelen lévő, kifejezetten üres cella viszont továbbra is törlési szándék.
A meglévő `price_list_items` árak változatlanok maradnak, a kalkuláció nem publikál.

**Ehhez a javításhoz nincs új migráció, Composer install, npm build, kézi
fájlfeltöltés vagy .env módosítás.** A korábbi disztribútori migráció továbbra is
előfeltétel, a NAS-on már lefutott. A javítás önmagában nem állít át árlistát
és nem futtat kalkulációt. Telepítés után külön, ellenőrzött adatbeállítás kell:
`Distributor_EUR` típusa distributor, a meglévő `Retail_SK` megjelenítési
kapcsolat megtartásával és `Wholesale_EU` kalkulációs forrással. Ha valaki már
korábban átállított egy árlistát, a törölt kisker kapcsolatot a javítás nem
találja ki automatikusan; azt ellenőrzött előzményből kell visszaállítani.

Csak külön jóváhagyott NAS-telepítéskor a pricing worktree-ben:

```powershell
git add -- app/Models/PriceList.php app/Filament/Resources/PriceLists/Schemas/PriceListForm.php app/Filament/Pages/PriceListImport.php tests/Feature/DistributorCalculationTest.php docs/huf-retail-pricing.md
git commit -m "Preserve distributor retail display links independently of pricing sources"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

WePanel csak külön engedéllyel, éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

## EUR disztribútori árak a nagyker munkalapon (2026-10-15)

Az **Árképzés → Nagyker árak → EUR** fülön a nagyker sor mellett külön,
kapcsolható disztribútori oszlopok és önálló műveletek jelennek meg.
A HUF fülön nincsenek disztribútori oszlopok. Nem keletkezik külön menüpont.

### Beállítás és képlet

1. Az árlistatörzsben hozz létre **Disztribútori (EUR)** típusú, EUR pénznemű
   aktív árlistát. A **Forrás nagyker árlista** egy aktív, EUR nagyker árlista legyen.
   Ez külön kapcsolat (`source_wholesale_price_list_id`); nem a partnerportálon
   használt kapcsolt kisker árlista mezőjét értelmezzük át.
2. Rögzíts **Disztribútori kedvezmény** (`distributor_discount`) paramétert.
   Például **20** jelent 20%-ot. A megengedett tartomány 0-tól 100 alattig tart;
   a meglévő árlista/pénznem/főcsoport/modell szűkítések használhatók.
   Azonos elsőbbségű aktív paramétereknél hiba keletkezik, nem önkényes választás.
3. Adj meg saját, **distributor** típusú kerekítési szabályt, kifejezetten EUR-ra
   vagy a disztribútori árlistára. Nem használjuk automatikusan a nagyker vagy
   egy általános HUF-szabály kerekítését.
4. Az EUR munkalapon válaszd ki az árlistát, majd indítsd a
   **Disztribútori újraszámítás** műveletet. Egyetlen árlistánál automatikus
   a választás; többnél kifejezetten választani kell. A választás személyes beállítás.
   A táblázat ekkor a kiválasztott árlista forrás-nagyker sorait mutatja,
   nem sokszorozza meg a nagyker sorokat a disztribútori árlisták száma szerint.

`Végleges nettó nagyker ár × (1 − kedvezmény% / 100) → saját kerekítés = nettó disztribútori ár`

Példa: `1,98 EUR × (1 − 20 / 100) = 1,584 EUR → 0,01-re kerekítve 1,58 EUR`.
A forrás a manuális vagy tudatosan megtartott nagyker árat is figyelembe veszi.
A nagyker és az egész kisker-forráslánc legyen aktuális és felülvizsgálatmentes;
elavult forrásból nem készül jóváhagyható új kalkuláció.

### Saját ár, jóváhagyás és követhetőség

- Külön kedvezmény, kalkulált/manuális/végleges nettó EUR ár, státusz,
  felülvizsgálatjelzés és nettó/nettó szorzó kapcsolható be. A manuális eltérést
  piros/zöld szín és nyíl jelzi. A részletező ablak a bemeneteket, kerekítést és
  a saját jóváhagyási adatokat táblázatosan mutatja.
- A disztribútori manuális módosítás és az egyedi vagy **kijelölt sorok tömeges
  jóváhagyása** nem változtatja meg a nagyker árat vagy annak jóváhagyását.
  Külön művelet a disztribútori kalkulált ár elfogadása is.
- Az újraszámítás megőrzi a manuális/jóváhagyott végleges árakat. Megváltozott
  nagyker forrás, kedvezmény vagy kerekítés felülvizsgálatot kér, akkor is,
  ha a kerekített eredmény azonos. A forráslánc hibás újraszámításának jelzése
  is továbbterjed; a régi ár ettől még megmarad.
- A nettó/nettó szorzó: `bruttó EUR kisker / (1 + személyes ÁFA% / 100)
  / végleges nettó disztribútori ár`. A nagyker fül személyes ÁFA-mezőjét
  használja, kizárólag összehasonlításra; nem módosít árat/jóváhagyást.
  Üres ÁFA-nál nincs mutató. A szűrt számtani átlag két tizedessel,
  félkövér keretben látszik, nem csak az aktuális lapot veszi figyelembe.
- Rendezés, oszlopszűrés, numerikus Excel-export, tizedesjegyek és személyes
  oszlopbeállítások rendelkezésre állnak. A kapcsolódó sorokat kötegelve töltjük;
  nem indul minden táblázatsorhoz külön lekérdezés.
- A kalkulációs törzs általános szerkesztőlapja nem engedi megkerülni a kezelt
  kisker/nagyker/disztribútori árak saját manuális és jóváhagyási munkafolyamatát.
- Nincs automatikus publikálás a `price_list_items` táblába, és nem változik
  a partnerportál árazása. Lezárt árprojekt csak archív megtekintésre/exportálásra használható.

Az árlistafej-import új, **opcionális** oszlopa:
`source_wholesale_price_list_code`. Disztribútori árlistánál érvényes aktív EUR
nagyker kód szükséges. A fájlon belüli későbbi sorra hivatkozás is működik.
Ha meglévő disztribútori árlista importjából maga az oszlop hiányzik, a kapcsolat
megmarad; a kifejezetten üres vagy hibás kapcsolatot viszont nem fogadjuk el.

### Együttes telepítés: nagyker és disztribútor

**Új adatbázis-migráció szükséges:**
`2026_10_15_100000_add_distributor_pricing_sources`.
Két nullable forráshivatkozást és a kedvezmény mentett százalékát adja hozzá;
nem tölti át és nem írja felül a meglévő árakat/fordításokat.
Az alábbi nagyker fejezet migrációmentessége csak az önálló nagyker lépésre
vonatkozott; a mostani együttes csomagra már ez az új migráció érvényes.

Nem kell Composer install, npm build, kézi fájl-/assetfeltöltés vagy `.env` módosítás.
A használat előtt a fenti disztribútori árlistakapcsolatot, paramétert és
kerekítési szabályt be kell állítani. Új külön disztribútori oldaljog nincs;
a nagyker oldal és a kalkulációs sorok alább leírt jogosultságai érvényesek.
`shield:generate --all` nem szükséges.

A helyi nagyker és disztribútori módosításokat együtt kell telepíteni.
Csak külön kérésre, a pricing worktree-ben, a változáslista ellenőrzése után
(a `.tmp` ellenőrzési fájljait nem szabad hozzáadni):

```powershell
git add -- app/Filament/Pages/PriceListImport.php app/Filament/Pages/PricingWholesaleCalculations.php app/Filament/Resources/PriceLists app/Filament/Resources/PricingCalculationRows app/Filament/Resources/PricingParameters/Schemas/PricingParameterForm.php app/Filament/Support/AdminResourceTable.php app/Filament/Support/Concerns/HasPricingProjectContext.php app/Filament/Support/Actions/CalculateWholesaleAction.php app/Filament/Support/Actions/CalculateDistributorAction.php app/Filament/Support/Actions/DistributorReviewActions.php app/Models/PriceList.php app/Models/PricingCalculationRow.php app/Services/Pricing database/migrations/2026_10_15_100000_add_distributor_pricing_sources.php resources/views/filament/pages/pricing-cost-calculations.blade.php resources/views/filament/pricing/wholesale-calculation-details.blade.php resources/views/filament/pricing/distributor-calculation-details.blade.php tests/Feature/WholesaleCalculationTest.php tests/Feature/DistributorCalculationTest.php tests/Feature/DatabaseMigrationTest.php docs/huf-retail-pricing.md
git commit -m "Add wholesale and EUR distributor pricing workflows"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

A NAS-telepítő futtatja a migrációt és a cache-frissítést.
WePanelen csak külön jóváhagyott élesítéskor, az éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan migrate --force
/opt/alt/php83/usr/bin/php artisan optimize
```

Ellenőrzés: mind a **46 célzott nagyker/disztribútori teszt sikeres (271 assertion)**,
beleértve az általános szerkesztőlap-védelmet is.
A teljes 258 tesztes futásban 255 sikeres; változatlanul két ismert
admin-erőforrás-darabszámelvárás és az Excel-dátumképlet teljes csomagban jelentkező
eltérése hibázik (1777 assertion összesen). A disztribútori Filament-nézet világos és sötét
képernyőképe is ellenőrizve; ez tesztadatokból előállított helyi nézet, nem NAS-próba.

## Nettó nagyker árak — HUF és EUR (2026-10-15)

Új menü: **Árképzés → Nagyker árak**, közös árprojekt-választóval, HUF/EUR
fülekkel. Az árprojekt státusza szabályozza a feldolgozhatóságot; a lezárt
projektek archív, csak olvasható nézetben listázhatók/exportálhatók.

### Képlet és árlistakapcsolat

`Bruttó, végleges kisker ár ÷ Nagyker szorzó → nagyker kerekítés → korrekció = nettó nagyker ár`

- A **Nagyker szorzó** a partner bruttó kisker / nettó nagyker aránya.
  A korábbi `wholesale_margin` paraméterkód megmarad; a felületi elnevezés
  változik. Például **2.5** szorzót kell megadni, nem 150-et vagy 2.5%-ot.
  A paramétereket/árlistákat és meglévő értékeiket nem alakítjuk át automatikusan.
- Nincs külön ÁFA-levonás a nagyker ár számításában. HUF példa:
  `1990 / 2.5 = 796 → százasra kerekítve 800 Ft nettó nagyker`.
- A forrás a nagyker árlista meglévő **Kapcsolt kisker árlista**
  (`retail_price_list_id`) mezője. Aktív, azonos pénznemű kisker kapcsolat
  kötelező; nem találgatunk és nem írjuk át a partnerportálon is használt kapcsolatot.
  HUF kiskerből HUF nagyker, EUR kiskerből EUR nagyker készül.
- A forrás az adott árprojekt aktuális végleges kisker kalkulációs sora,
  beleértve a manuális/megtartott árat. Nem a publikált árlistatételből számolunk.
  Felülvizsgálandó vagy elavult kisker forrás nem használható.
- A szorzó feloldása árprojekt/árlista/pénznem és a meglévő szűkítési
  hierarchia alapján történik; a főcsoport- és modellfelülbírálás is működik.
  Azonos elsőbbségű aktív nagyker paramétereknél hibát naplózunk, nem választunk önkényesen.
- Nagyker típusú kerekítési szabály kell. HUF-nál lehet globális (például
  százasra kerekítés); EUR-nál kifejezetten EUR-hoz vagy a célárlistához
  tartozó szabály kell, nehogy a globális HUF-kerekítés érvényesüljön.

### Tényleges és nettó/nettó szorzó

`Tényleges nagyker szorzó = bruttó kisker ár / végleges nettó nagyker ár`

`Nettó/nettó szorzó = bruttó kisker ár / (1 + ÁFA% / 100) / végleges nettó nagyker ár`

- A HUF összehasonlításnál a kért, rögzített **27%** nettósítást használjuk.
- Az EUR fülön, a kisker árakat tartalmazó táblázat fölött külön **ÁFA %**
  mező van. Bevitelt lezárva az összehasonlítás frissül. Pontot és vesszőt
  is elfogad; 0–100 közötti érték adható meg, a 0% is érvényes.
- Az EUR ÁFA **felhasználónként megjegyzett** megtekintési beállítás,
  nem közös árképzési paraméter. Más kolléga beállítását nem változtatja.
  Üresen hagyva nincs nettó/nettó szorzó/átlag; nem feltételezünk országot vagy kulcsot.
- Az ÁFA módosítása nem ír át árat, kalkulációs snapshotot, státuszt,
  jóváhagyást, és nem indít újraszámítást. Archív vagy csak olvasási
  hozzáféréssel is megadható a saját összehasonlító kulcs.
- A nettósítást teljes pontossággal használjuk a mutatóhoz, köztes
  árkerekítés nélkül. A kijelzett tizedesek állítása nem módosít számítást.
- A két tényleges mutató szűrt számtani átlaga a fejlécben két tizedessel,
  félkövér, keretezett jelzésként jelenik meg. Nem csak az aktuális lapot
  számolja, és nem összesített árak hányadosát képezi.

### Munkafolyamat és védelem

- Pénznemenként egy kiválasztott nagyker árlista, illetve az **Összes nagyker
  ár újraszámítása** gombbal minden aktív HUF/EUR nagyker árlista számolható.
  Egyetlen célárlistánál automatikus a választás; többnél választót kapunk.
- A teljes futás az összes árlistakapcsolatot és a forrássorok meglétét
  az első módosítás előtt ellenőrzi, és egy tranzakcióban fut. Váratlan
  hiba visszaállítja a műveletet. Sorhibát kihagy és a **Kalkulációs hibák**
  menüben közös futásazonosítóval naplóz.
- A megszokott manuális ár, piros/zöld eltérés és nyíl, egyedi/tömeges
  jóváhagyás, kalkulált ár elfogadása és részletező táblázatos ablak elérhető.
- A manuális és jóváhagyott végleges árak újraszámításkor megmaradnak.
  Változó forrás, paraméter vagy kerekítési feltétel felülvizsgálatot igényel,
  akkor is, ha a kerekített új ár ugyanaz lenne. Újraszámítás után tudatosan
  megtartható/jóváhagyható a régi ár, vagy elfogadható az új kalkulált ár.
- HUF kisker és bekerülési módosításnál a közvetlen HUF nagyker, továbbá
  a közvetett EUR kisker → EUR nagyker függőségek is jelölést kapnak.
  EUR kisker változása az ahhoz kapcsolt nagyker árakat jelöli.
- Elavult bemenetnél a manuális átírás/jóváhagyás/elfogadás is blokkolt,
  újraszámítás szükséges. A szerver a jogosultságot és projektstátuszt frissen ellenőrzi.
- Rendezés, mezőnkénti szűrés, numerikus Excel-export, oszlopválasztás,
  sorrend/szélesség és tizedesbeállítások rendelkezésre állnak. A nagyker
  megjelenítési beállításai a kisker beállításoktól függetlenek.
- A kalkuláció **nem publikálja** a nagyker árakat a `price_list_items`
  táblába, és nem módosítja a partnerportál árait. A publikálás külön későbbi lépés.

### Telepítés és szerepkörök

Ellenőrzés: a 20 új nagyker teszt sikeres (114 assertion), beleértve a bruttó/nettó
képletet, személyes EUR ÁFA-t és változatlan ár/jóváhagyás adatokat, felülbírálást,
forrásváltozás/árfolyam/költség függőségeket, ármegőrzést, tömeges jóváhagyást,
szerepköröket, archív módot, szűrt/lapozástól független átlagokat és numerikus exportot.
A teljes csomag 233 tesztjéből 230 sikeres (1628 assertion összesen); a korábban
is hibázó két admin-erőforrás-darabszámellenőrzés és a teljes futásban jelentkező
Excel-dátumképlet-eltérés megmaradt. Ezek kódját ebben a fejlesztésben nem módosítjuk.
A HUF és EUR Filament-táblázat tesztadatokból készült képernyőképe ellenőrizve,
az EUR ÁFA-mező és a két átlag világos/sötét témában is olvasható.

**Nincs új migráció, Composer install, npm build, kézi fájlfeltöltés vagy
.env módosítás.** A meglévő kalkulációs táblát, `wholesale` típust és forráshivatkozást
használjuk; az EUR ÁFA az `admin_ui_preferences` táblában személyes beállítás.

Új oldaljog: **View:PricingWholesaleCalculations** az Oldalak fülön.
Mellé `ViewAny:PricingCalculationRow` szükséges; a részletekhez `View`,
a manuális árhoz/jóváhagyáshoz `Update:PricingCalculationRow`, újraszámításhoz
ezen felül `Create:PricingCalculationRow` és `Update:PricingProject` is kell.
A super_admin automatikusan eléri; más szerepköröknek külön kell engedélyezni.
A szerepkör mentése létrehozza a kijelölt oldaljogot, `shield:generate --all`
nem szükséges; meglévő policyfájlokat nem generálunk felül.

A használat előtt a nagyker árlisták kapcsolt kisker árlistáját, a **Nagyker
szorzó** paramétert és a nagyker kerekítési szabályokat kell ellenőrizni/beállítani.
A telepítés csak külön kérésre történik. Git/NAS a pricing worktree-ben:

```powershell
git add -- app/Services/Pricing/WholesaleCalculator.php app/Services/Pricing/WholesaleCalculationService.php app/Services/Pricing/WholesalePriceReviewService.php app/Services/Pricing/PricingParameterResolver.php app/Services/Pricing/RetailCalculationDependencyService.php app/Services/Pricing/RetailPriceReviewService.php app/Models/PricingCalculationRow.php app/Filament/Pages/PricingWholesaleCalculations.php app/Filament/Resources/PricingCalculationRows/Tables/WholesaleCalculationsTable.php app/Filament/Resources/PricingCalculationRows/Tables/HufRetailCalculationsTable.php app/Filament/Resources/PricingParameters/Schemas/PricingParameterForm.php app/Filament/Support/Actions/CalculateWholesaleAction.php app/Filament/Support/AdminResourceTable.php app/Filament/Support/Concerns/HasPricingProjectContext.php resources/views/filament/pages/pricing-cost-calculations.blade.php resources/views/filament/pricing/wholesale-calculation-details.blade.php tests/Feature/WholesaleCalculationTest.php docs/huf-retail-pricing.md
git commit -m "Calculate HUF and EUR net wholesale prices with personal VAT comparisons"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

WePanel csak külön engedéllyel, az éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

## HUF bruttó kisker kalkuláció

Az **Árképzés → HUF kisker árak** munkafelület az árprojekt szezonjának
mentett, végleges HUF bekerülési értékeiből számol. Az árprojekt megtekintő
és szerkesztő oldaláról is indítható. Egy kiválasztott vagy az összes aktív,
HUF pénznemű kisker árlistára futtatható. Az árlistatörzs szezonfüggetlen;
a kalkuláció szezonját az árprojekt határozza meg. Ugyanaz az árlista
több szezonban is használható, a publikált árak szezonja a tételekhez tartozik.

## Devizás kisker árak: EUR, CZK, RON, PLN

Az **Árképzés → Devizás kisker árak** egyetlen munkafelület, pénznemgombokkal.
A kiválasztott pénznem felhasználónként megmarad. Az árprojekt-választó és
archív mód közös a bekerülési, HUF és devizás oldallal; egyszerre csak egy
projekt egy pénznemének sorai töltődnek be. Pénznemváltáskor a kijelölés,
szűrés és nyitott művelet törlődik, az oszlopbeállítások megmaradnak.

Az **újraszámítás** ablakában a **forrás HUF kisker árlistát** és a kijelölt
deviza **célárlistáját** automatikusan választjuk ki, ha csak egy-egy aktív
kisker árlista lehetséges. Csak a nem egyértelmű oldalon jelenik meg választó.
Több HUF árlistánál sem találgatunk; a megerősítés előtt választani kell.
Minden deviza közvetlenül a HUF-ból képződik, nem az EUR-ból:

`végleges HUF kisker ár / szezonárfolyam (HUF/deviza) × országszorzó → kerekítés → korrekció`

### Összes devizás árlista újraszámítása

Az **Összes devizás kisker újraszámítása** gomb a kiválasztott, nem lezárt
árprojekt minden aktív EUR/CZK/RON/PLN kisker célárlistáját feldolgozza.
Nem csak az aktuális pénznemfül, táblázatszűrés vagy lapozás sorait számolja.
Egy pénznem több országárlistája is külön cél: például az EUR-os RETAIL_SK
és RETAIL_EU egyaránt szerepel. A pénznemet a kapcsolt devizatörzs alapján
azonosítjuk, nem az árlistakód végéből. A HUF árakat ez a gomb nem számolja újra.

- Egy HUF forrásnál a párosítás automatikus; több forrásnál célárlistánként
  választható HUF forrás. Minden célárlista pontosan egyszer kerül a tervbe.
- A rendszer az összes párosítást még az első módosítás előtt ellenőrzi.
  Hiányos, érvénytelen vagy időközben inaktívvá vált választással nem indul el.
- A művelet megerősítést kér. A már kiszámított sorok egyedi/tömeges
  jóváhagyási folyamata nem változik.
- A manuális és jóváhagyott végleges árak megmaradnak; megváltozott
  bemenetnél a meglévő szabályok szerint felülvizsgálandó jelölést kapnak.
- A feldolgozott árlisták és létrehozott/frissített/kihagyott/felülvizsgálandó
  sorok összesítve jelennek meg. A célárlisták közös futásazonosítót kapnak.
  Soronként hibás bemenetnél a sor kimarad és naplózódik; váratlan hiba vagy
  futást akadályozó feltétel esetén a teljes művelet adatbázis-módosítása visszaáll.
- Az új gomb a meglévő újraszámítási jogosultságokat használja; archív
  projektben és csak olvasási jogosultsággal nem érhető el.

Ehhez a bővítéshez **nem kell migráció, Composer install, npm build, kézi
fájlfeltöltés, új jogosultság vagy konfigurációmódosítás**. Telepítés után a
szokásos cache-törlés és újraépítés szükséges. Git/NAS parancsok a pricing worktree-ben:

```powershell
git add -- app/Filament/Pages/PricingForeignRetailCalculations.php app/Filament/Support/Actions/CalculateForeignRetailAction.php app/Services/Pricing/ForeignRetailCalculationService.php app/Services/Pricing/ForeignRetailPriceListResolver.php tests/Feature/ForeignRetailCalculationTest.php docs/huf-retail-pricing.md
git commit -m "Recalculate all foreign retail price lists with unambiguous pairing"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

WePanel élesítés csak külön engedéllyel, az éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

Ellenőrzés (2026-10-15): a devizás kalkuláció 33 tesztje / 208 assertion
sikeres. A teljes futtatás a négy utolsó peremhelyzet-teszt hozzáadása előtti
203 tesztből 200-at teljesített: a két ismert admin-erőforrás-darabszám
eltérés mellett az Excel-import `date formula` esete hibázott. Az érintett
dátumteszt öt esete külön futtatva sikeres (15 assertion); a teljes futásban
jelentkező eltérés oka további vizsgálatot igényel. Az importkódot és az
admin-darabszámteszteket ez a bővítés nem módosítja. Pint és diff-ellenőrzés sikeres.

### Bekerülési szorzó és kiemelt átlagok (2026-10-15)

A devizás kisker listák új **Bekerülési szorzó** oszlopa:

`végleges devizás kisker ár × mentett HUF/deviza árfolyam ÷ a kapcsolt HUF kisker sor bekerülési alapja`

Ez nem az országszorzó: a bekerülési értékhez viszonyított teljes szorzó,
a kerekítés és a manuális/megtartott ár hatásával együtt. A meglévő
országszorzó oszlop megmarad. A devizás sor `base_price` mezője átváltott
HUF kisker árat tárol, ezért nem abból osztunk. A HUF forrás `base_price`
értékét használjuk; az a HUF újraszámításkor frissül. A visszaváltás mentett
árfolyama csak devizás újraszámításkor frissül, nem egy árfolyamtörzs-szerkesztéstől.

- Az új oszlop rendezhető, kereshető, ki/be kapcsolható és Excelbe
  számként exportálható. A sorok tizedesjegyei a Tizedesjegyek ablakban állíthatók.
- Mindkét devizás szorzó és a HUF kisker szorzó fejléce a teljes szűrt
  találathalmaz számtani átlagát mutatja, nem csak az aktuális lapot és
  nem árösszegek hányadosát. Projekt-, pénznem-, árlista- és keresési szűrésre frissül.
- Az átlagok mindig **két tizedesjeggyel**, félkövér, keretezett, világos/sötét
  témához igazodó kék jelzésben látszanak. Az egyedi sorok tizedesbeállítása
  nem változtatja az átlagok két tizedesét vagy a számítás pontosságát.
- Hiányzó/nem pozitív bekerülési alap vagy árfolyam, illetve hiányzó vagy
  más projekt/termék/szín forrása esetén `-` jelenik meg; ezek nem kerülnek az átlagba.
- Az átlag, rendezés és keresés SQL-ben történik; a cellákhoz a források
  hat szükséges mezője egy közös lekérdezéssel töltődik. Nincs soronkénti
  lekérdezés vagy új adatbázismező. A kalkulációs és jóváhagyási adatok változatlanok.

Migráció, Composer install, npm build, kézi feltöltés, jogosultság- vagy
konfigurációmódosítás **nem szükséges**. A Blade-ben lévő CSS miatt sem kell
Vite build. A szokásos Laravel cache-törlés/újraépítés szükséges telepítéskor.

Ellenőrzés: 39 devizás kalkulációs teszt (316 assertion), valamint 78
kapcsolódó HUF/tizedesbeállítás/árprojekt-kontextus/teljesítmény teszt
(722 assertion) sikeres. Összesen 117 teszt / 1038 assertion. Pint és
`git diff --check` sikeres. A valódi Filament-táblázat világos témájú,
tesztadatokból renderelt képernyőképén a két szorzó és a két tizedes,
félkövér, keretezett átlagjelzés vizuálisan ellenőrizve. A teljes tesztcsomagot
ebben a körben nem futtattuk újra.

```powershell
git add -- app/Models/PricingCalculationRow.php app/Filament/Pages/PricingForeignRetailCalculations.php app/Filament/Pages/PricingHufRetailCalculations.php app/Filament/Resources/PricingCalculationRows/Tables/HufRetailCalculationsTable.php app/Filament/Support/AdminResourceTable.php app/Filament/Support/Concerns/HasPricingProjectContext.php resources/views/filament/pages/pricing-cost-calculations.blade.php tests/Feature/ForeignRetailCalculationTest.php tests/Feature/HufRetailCalculationTest.php tests/Feature/PricingDecimalPreferencesTest.php docs/huf-retail-pricing.md
git commit -m "Show foreign retail cost multipliers and highlight filtered averages"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

WePanel csak külön engedélyezett élesítéskor, az éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

### Devizás kalkulációs bemenetek

- A HUF forrás manuális/megtartott végleges ára az alap, nem feltétlenül a
  kalkulált HUF ár. A forrássornak aktuálisnak és felülvizsgálattól mentesnek kell lennie.
- Az árfolyam az `exchange_rates` táblából jön, a projekt szezonjára és a
  célpénznemre: aktív, pozitív `rate_to_huf`. Hiányzó adatnál nem számolunk 1-es árfolyammal.
- Az **Országszorzó** a meglévő árképzési paraméter, nem százalék:
  például `1,10` = 10%-kal magasabb ár, `1` = változatlan.
  A meglévő globális → ország → főcsoport → modell hierarchia,
  valamint árlista/pénznem-specifikus beállítás érvényesül.
- A kisker kerekítési szabályt a devizához vagy célárlistához kell rögzíteni.
  A globális HUF 1000/-10 szabályt nem használjuk automatikusan devizákhoz.
  EUR példa: `round_to = 1`, mód = legközelebbi, korrekció = `-0,05`.
  A CZK/RON/PLN szabályait külön, a kívánt árképzés szerint kell megadni.
- Nem hozunk létre automatikusan devizát, árlistát, árfolyamot, szorzót vagy
  kerekítési szabályt, és nem írunk felül meglévő beállítást.
- Hibás/hiányzó bemenetnél a sor kimarad, az ok a **Kalkulációs hibák** menüben
  megmarad. Meglévő árát nem írjuk át; felülvizsgálandónak jelöljük.
- A **Részletek** valódi táblázatban mutatja a mentett HUF forrásárat,
  forrásárlistát, árfolyamot, országszorzót, kerekítést és eredményt.
  Az átlagolt szorzó a devizás oldalon effektív **országszorzó**:
  végleges devizás ár / átváltott HUF kisker ár, nem bekerülési haszonkulcs.
- Manuális ár, piros/zöld eltérésnyíl, kijelölés, tömeges/egyedi jóváhagyás,
  tizedesbeállítás, oszlopválasztás, oszlopszélesség és numerikus Excel-export megmarad.
  A HUF-ban értelmezett cél-beszerzési ár oszlopot a devizás oldalon nem mutatjuk.
- Bekerülési/HUF forrásváltozás jelöli az érintett devizás sorokat is.
  Jóváhagyott/manuális ár megmarad, az új kalkulált ár csak felhasználói döntéssel válik véglegessé.
  Árfolyam vagy paraméter változtatás után újraszámítás szükséges;
  elavult kalkulációval nem lehet jóváhagyni vagy manuális árat menteni.
- A kalkuláció továbbra sem publikál automatikusan a `price_list_items` táblába.
  Lezárt projekt csak archív megtekintésre/exportálásra választható.

### Előző szezon kisker árának összehasonlító oszlopa

A HUF és mind a négy devizás listában szerepel az **Előző szezon kisker** oszlop.
Az aktuális árprojekt szezonkódjából keressük az előző, azonos típusú szezont:
`W27 → W26`, `S27 → S26`. Nem a szezon ID-ja, sorrendje vagy aktív állapota számít.
Nem támogatott szezonkód esetén nincs automatikus pár. Automatikus módban ár
hiányában még egy korábbi azonos típusú szezonra visszanézünk (`W27 → W26 → W25`,
`S27 → S26 → S25`), akkor is, ha a közvetlen előző szezon törzsadata hiányzik.

A párosítás **Magyar név** (`products.name_hu`) alapján történik:
mindkét oldalon levágjuk a saját szezonkóddal egyező három karaktert, vagy a saját
évszámnak megfelelő utolsó két karaktert. Így a `PEAKW27–PEAK26`,
`PEAK27–PEAKW26`, `PEAK27–PEAK26`, illetve az első szezonos `PEAK` is párosítható.
`NACKW25` végéről W26-ban nem vágunk le semmit. A név széleit és kis/nagybetűs
eltéréseit normalizáljuk; azonos márkán belül pontosan egy találat szükséges.
Hiányzó név vagy több találat esetén nem választunk önkényesen.

A kijelzett érték a pár **azonos árlistához és korábbi szezonhoz tartozó aktuális
`price_list_items.net_price` értéke**, nem a régi kalkulált ár, nem más árlista ára,
és nem számoljuk át másik pénznemről. Hiányzó pár/ár esetén `-` jelenik meg,
nem nulla. A tooltip megkülönbözteti a többértelmű párt, a kizárt párosítást
és a meglévő párhoz hiányzó árlistatételt. Az oszlop rendezhető, szűrhető,
tizedesei beállíthatók és Excelbe valódi számként kerül. A tooltip jelzi a forrás
szezonkódját; a termékenkénti árkezelésben az ár mellett is megjelenik (pl. W25).

A közvetlen előző szezon ára elsőbbséget kap; a nulla valódi ár, nem hiány.
Többértelmű névegyezést nem fedünk el egy régebbi szezon árával. A kézi párosítás
és a kézzel beállított „nincs pár” nem indít tartalék keresést.
Az előző évi beszerzési ár továbbra is a közvetlen előző szezon párjához és saját
árfolyamához kötött; az árlistás tartalék keresés ezt nem változtatja meg.

A sor **Előző szezon párosítása** műveletével:

- **Automatikus névegyezés**: visszaállítható, olvasáskor frissen számolt párosítás;
- **Kézi párosítás**: más nevű termék is választható az előző azonos típusú szezonból;
- **Nincs előző szezonbeli pár**: az automatikus találat tudatosan kizárható.

A kézi választást a terméken tároljuk (`previous_season_product_id` és
`previous_season_match_override`), így minden árlistán ugyanaz a termékpár érvényes.
Az automatikus párosítás megtekintéskor nem ír az adatbázisba. A párosítás
nem módosítja az árakat, kalkulációt vagy jóváhagyási státuszt.
Az olvasás a listák lekérdezésekor (szűrés/rendezés/export), illetve a
termékenkénti árnézet összeállításakor történik. Nincs külön importálási vagy
újrakalkulálási lépése. A keresés név/márka szerint csoportosított SQL-t használ,
nem termékenként indít adatbázis-kérést. A 2026-12-04-i helyi SQLite-próbában
400 modell lekérdezése 9 kérés / kb. 1050 ms helyett 3 kérés / kb. 17 ms volt;
400 tényleges tartalék keresés is 3 kérés / kb. 71 ms. Ezek lekérdezési idők,
nem a teljes oldal betöltési ideje, és nem éles szerveren mért adatok.
Kézi módosításhoz kalkulációs sor **Update** és termék **Update** jog is szükséges.

### Rejtett történeti oszlopok és szűrési teljesítmény (2026-12-04)

A HUF/devizás kisker-, nagykerlisták és a teljes áttekintés a történeti árakat csak akkor
kérik a sorokhoz, ha az érintett oszlop látható, vagy aktív keresés/rendezés igényli.
A `PricingHistoricalColumns` közös réteg a tényleges SELECT előtt ellenőrzi az
aktuális oszlopbeállítást. A darabszám- és átlaglekérdezésekbe nem teszi bele a
csak megjelenítéshez szükséges történeti SELECT-mezőket. Az aktív szűrőfeltételeket
ezek is változatlanul kiértékelik: az átlag továbbra is a teljes szűrt halmazé.

Az előző/aktuális beszerzési ár mellé a megfelelő pénznem is betöltődik akkor is,
ha a külön pénznemoszlop rejtett. Ha csak a pénznemoszlop látható, a szükségtelen
ármezőt nem kérjük le. A kisker előző árának tooltipjéhez szükséges párosítási és
forrásszezon-adatok együtt töltődnek be az árral. A szűrés, rendezés, a kizárólag
látható oszlopokat tartalmazó Excel-export és az oszlopok visszakapcsolása megmarad.
A termékenkénti árkezelés továbbra is lekéri az ott bemutatott korábbi árakat.

A helyi diagnosztikai próbában (400 modell, 100 sor/lap, aktuális és korábbi USD
beszerzési árak) a modellkód szerinti szűrés SQL-ideje látható történeti oszlopokkal
kb. 186 ms, azok elrejtésével kb. 10 ms volt. A teljes tesztművelet ideje kb.
4,5 s-ról 2,2 s-ra csökkent; az oldal generálásának is van költsége. Ezek helyi
SQLite/Livewire-tesztadatok, nem a teszttárhelyen mért válaszidők.

Ellenőrzés: `PricingHistoricalColumnsTest`, `PreviousSeasonRetailPriceTest`,
`PricingMultiplierAverageTest`, láthatóoszlop-export és inkrementális rács tesztek.
Nincs migráció, üzleti adatváltozás, új jogosultság vagy külső függőség.

### Több árprojekt és teljes történeti áráttekintés (2026-12-07)

A **Teljes áráttekintés** tetején az Árprojektek kereshető, többválasztós mező.
A kiválasztást felhasználónként megjegyezzük, a többi árképzési oldal továbbra is
egy projektet kezel. Kiválasztás nélkül nincs lista. A nyitott és az archív
projektek továbbra is külön választhatók; az archív nézetben nincs szerkesztés.
Minden sorban megjeleníthető az árprojekt neve és a szezonkód. A többprojektes
nézet nem vonja össze azonos modell/szín különböző projektekhez tartozó árait.

Minden megjelenített árlistához külön **Előző szezon [pénznem]** oszlop tartozik:
kisker, nagyker, disztribútor és outlet árakhoz egyaránt. A forrás a párosított
termék azonos árlistájának `price_list_items.net_price` értéke, nem a kalkulációja.
Több szezon együttes megjelenítésekor minden sor a saját árprojektje szezonjából
keresi az előzményt. Az eddigi kézi párosítás, kizárás, egyértelmű névegyezés és
legfeljebb két korábbi azonos típusú szezon szabálya megmarad. A korábbi
beszerzési ár továbbra is csak a közvetlen előző szezonhoz és annak árfolyamához
kötött. Hiányzó árnál gondolatjel jelenik meg, nincs más pénznemről helyettesítés.

A devizás normál kisker árakhoz **Végleges országszorzó** is tartozik:
`végleges devizás kisker / átváltott HUF kisker alap`. Ez tartalmazza a kerekítés,
a kézi ár és a megtartott jóváhagyott ár hatását is, nem pusztán a paraméter értéke.

Az **Outlet_HU** és **Outlet_CZ** ugyanazokat az adatokat adja: végleges és korábbi
ár, minimális kedvezményparaméter, bekerülési szorzó, állapot, szükség esetén
árfolyam. A kapcsolódó normál kiskerhez beállított aktív outlet árlista oszlopai
akkor is választhatók, ha még nincs kalkuláció; ez nem számít vagy ment új árat.
A korábbi „Bruttó kisker / ár” helyett **Végleges outlet kedvezmény %** szerepel:
`(1 − végleges outlet ár / a forrásként kapcsolt normál kisker végleges ára) × 100`.
Csak azonos projekt/modell/szín/pénznem forrás használható; hiányzó vagy nulla
kisker alapnál nincs érték. A negatív kedvezményt nem rejtjük el vagy korlátozzuk.

A **Nagyker árak** HUF és EUR listájában is elérhető az **Előző szezon nagyker**
oszlop, az azonos nagykerárlista mentett nettó árával. Az új számmezők rendezhetők,
oszloponként kereshetők, ki-/bekapcsolhatók, tizedeseik állíthatók és Excelbe
számként exportálhatók. Rejtett, kereséshez/rendezéshez sem szükséges történeti
árakat a rekordlekérdezés nem számol, a számláló és az átlag sem kap felesleges
történeti SELECT-oszlopokat. Nincs migráció vagy publikáltár-változás.

Ellenőrzés: a teljes csomag 180/182 tesztje sikeres (1285 ellenőrzés).
A két korábbi admin-resource darabszám-elvárás továbbra is hibás (30 helyett
32, illetve 31); új funkcionális teszthiba nincs. Az új devizás és szezonpárosítási
tesztek lefedik a négy pénznemet, manuális/megőrzött árakat, újraszámítást,
jogosultságokat, archív módot, hiányzó adatokat, kézi és többértelmű párokat,
ékezetes neveket, Excel-számcellákat, szűrést/rendezést és a 400 modelles lekérdezést.
A szélességmentés a devizás oldalon sem rendereli újra a táblázatot.
A tesztek helyi SQLite adatbázison futottak; valódi böngészős és NAS/MariaDB
ellenőrzés a kihelyezéskor még szükséges. A PHP-formázás és diff-ellenőrzés rendben.

### Telepítés és jogosultságok ehhez a fejlesztéshez

**Új migráció szükséges:**
`2026_10_14_120000_add_foreign_retail_sources_and_previous_season_pairs`.
Ez csak új, opcionális forrás/párosítás mezőket ad hozzá. Meglévő árakat,
árlistatételeket, fordításokat vagy jóváhagyásokat nem ír át.
Composer install, npm build, kézi assetfeltöltés és .env-módosítás nem szükséges.

A szerepköröknél az új oldaljog **View:PricingForeignRetailCalculations**
és a kalkulációs sor **View any** joga kell a menühöz/listához. Sorrészletekhez
**View**, manuális árhoz/jóváhagyáshoz **Update**, újraszámításhoz a kalkulációs
sor **Create + Update**, valamint árprojekt **Update** kell.
Nem adunk automatikusan jogot meglévő szerepköröknek. Super admin látja az új oldalt.
A szerepkör mentésekor a Shield létrehozza a szükséges oldaljogot;
külön `shield:generate --all` nem szükséges, meglévő policyt nem írunk felül.

Git/NAS, külön kihelyezési kérés után, a pricing worktree-ben:

```powershell
git add -- app/Filament/Pages/PricingHufRetailCalculations.php app/Filament/Pages/PricingForeignRetailCalculations.php app/Filament/Resources/PricingCalculationRows/Tables/HufRetailCalculationsTable.php app/Filament/Support/Actions/CalculateForeignRetailAction.php app/Filament/Support/Actions/PairPreviousSeasonProductAction.php app/Filament/Support/AdminResourceTable.php app/Filament/Support/Concerns/HasPricingProjectContext.php app/Models/Product.php app/Models/PricingCalculationRow.php app/Services/Pricing/ForeignRetailCalculator.php app/Services/Pricing/ForeignRetailCalculationService.php app/Services/Pricing/PreviousSeasonRetailPriceService.php app/Services/Pricing/RetailCalculationDependencyService.php app/Services/Pricing/RetailPriceReviewService.php database/migrations/2026_10_14_120000_add_foreign_retail_sources_and_previous_season_pairs.php resources/views/filament/pages/pricing-cost-calculations.blade.php resources/views/filament/pricing/retail-calculation-details.blade.php tests/Feature/ForeignRetailCalculationTest.php tests/Feature/PreviousSeasonRetailPriceTest.php tests/Feature/DatabaseMigrationTest.php docs/huf-retail-pricing.md
git commit -m "Add foreign retail pricing and previous-season product comparisons"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

A NAS-frissítő futtatja a `migrate --force`, `optimize:clear` és `optimize`
lépéseket. Ez a mellékág fejlesztése, az éles rendszer nem változik.
WePanelen csak külön jóváhagyott élesítés és az éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan migrate --force
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

## Közös árprojekt-választó és archív nézet

A **Bekerülési értékek** és **HUF kisker árak** munkafelületen először
árprojektet választunk. A szezon az árprojektből következik: nincs külön
szezonválasztó, és a szezon aktív jelölője vagy határideje nem korlátozza a munkát.
A feldolgozhatóságot kizárólag az árprojekt státusza határozza meg:
`draft` (Tervezet) és `active` (Aktív) feldolgozható, `closed` (Lezárt) nem.
Az árprojekt korábbi `active` jelölője sem feltétele a kalkulációnak.

- Egyszerre csak egy árprojekt sorai töltődnek be. Több választható projektnél
  választás nélkül üres a lista; pontosan egy projektnél automatikusan kiválasztjuk.
- A választás és az archív mód felhasználónként az `admin_ui_preferences`
  táblában megmarad (`pricing_workspace_project_context`), a két munkafelület közösen használja.
- Az **Archív megtekintés** kizárólag lezárt projektek kiválasztását engedi.
  Az archív munkafelületen a sorok olvashatók, szűrhetők, rendezhetők és
  Excelbe exportálhatók; újraszámítás, paramétermódosítás, manuális kiskerár,
  jóváhagyás és tömeges törlés nem indítható.
- A táblázat, export, tömeges műveletek és átlagos szorzó szerveroldali
  lekérdezése is az adott projektre korlátozott. Projektváltáskor a függőben
  lévő szerkesztés, nyitott akció, kijelölés és keresés/szűrés törlődik.
  Az oszlopsorrend, láthatóság, szélesség és tizedesbeállítás megmarad.
- A projektválasztó nem ad új jogosultságot: a megtekintő szerepkör továbbra
  sem írhat. A kalkulációs szolgáltatások a tranzakcióban ellenőrzik a lezárást,
  így egy korábban megnyitott oldal sem menthet már lezárt projektet.

Ez eredetileg a devizás kiskerárak előkészítésének első lépése volt;
az EUR/CZK/RON/PLN munkafelület már szintén ezt a projektkontextust használja.
Nem zárunk le automatikusan régi projekteket: amelyeket ki szeretnénk venni
a feldolgozásból, azokat az **Árprojektek** törzsben **Lezárt** státuszra kell állítani.
Az archív korlátozás a két munkafelületre és kalkulációs szolgáltatásaikra
vonatkozik; nem adatbázisszintű zárolás, és nem szünteti meg a törzskezelő jogosultságokat.

Ehhez **nem szükséges új migráció, Composer install, npm build, kézi
fájlfeltöltés, .env-módosítás vagy Shield-generálás**. A meglévő felhasználói
beállítástáblát használjuk. A NAS-frissítés külön kihelyezési kérésre történik;
az éles WePanel-rendszert nem érinti.

Ellenőrzés a pricing worktree-ben:

Az új projektkontextus 14 tesztje és 118 ellenőrzése sikeres. A teljes
csomagban 148/150 teszt sikeres (1121 ellenőrzés); a két korábbról ismert
admin-resource darabszám-elvárás továbbra is hibás (30 helyett 32, illetve 31).
A PHP-formázás és a `git diff --check` rendben. Az új választót Livewire
renderelési teszt ellenőrzi, valódi böngészős vizuális ellenőrzés még nem történt.

```powershell
php -d memory_limit=256M -d extension=pdo_sqlite -d extension=sqlite3 infrastructure/scripts/test-worktree.php tests/Feature/PricingProjectContextTest.php tests/Feature/HufRetailCalculationTest.php tests/Feature/PricingAuthorizationTest.php
```

Git és NAS, külön kihelyezési kérés után, kizárólag a módosított fájlokkal:

```powershell
git add -- app/Filament/Pages/PricingCostCalculations.php app/Filament/Pages/PricingHufRetailCalculations.php app/Filament/Resources/PricingCalculationRows/Tables/HufRetailCalculationsTable.php app/Filament/Resources/PricingCalculationRows/Tables/PricingCalculationRowsTable.php app/Filament/Support/Actions/CalculateHufRetailAction.php app/Filament/Support/Concerns/HasPricingProjectContext.php app/Models/PricingProject.php app/Services/Pricing/CostCalculationAuthorization.php app/Services/Pricing/CostCalculationService.php app/Services/Pricing/HufRetailCalculationService.php app/Services/Pricing/PricingParameterAdjustmentService.php app/Services/Pricing/RetailPriceReviewService.php resources/views/filament/pages/pricing-cost-calculations.blade.php tests/Feature/HufRetailCalculationTest.php tests/Feature/PricingProjectContextTest.php docs/huf-retail-pricing.md
git commit -m "Scope pricing workspaces to a remembered project and add read-only archives"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

WePanelen csak külön engedélyezett élesítés és az éles ágba integrálás után,
az éles projekt könyvtárában:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

## Excel-export és tizedeselválasztó

A közös **Exportálás Excelbe** művelet az export gomb megnyomásakor látható
adatoszlopokat viszi a fájlba, az oszlopválasztóban alkalmazott sorrendben.
A kikapcsolt, feltételesen rejtett és műveleti oszlopok kimaradnak. A szűrés
és a sorbarendezés megmarad; az export továbbra is az összes szűrt sort,
nem csak az aktuális lapot tartalmazza. A tizedesformátumok a ténylegesen
exportált oszlopok helyéhez igazodnak. Minden adatoszlop kikapcsolásakor
figyelmeztetés jelenik meg, fájl nem készül. Ez a közös exportot használó
törzslistákra és kapcsolódó listákra is érvényes; a kötött ERP- és partnerárlista-
exportok struktúráját nem változtatja meg.

A közös admin-táblázat export a numerikus oszlopokat és a modell numerikus
castjait valódi Excel-számcellaként menti, a kapcsolódó rekordok mezőit is.
A kisker kalkuláció számított cél-beszerzési ára és kalkulációs szorzója is
számként kerül a fájlba. A szöveges azonosítók, kezdő nullák, üres értékek
és nulla számértékek megmaradnak; a százalékok egysége változatlan (12 = 12%).
Nem cserélünk pontot vesszőre szövegekben vagy az XLSX belső számformátumában.

A megjelenítés az Excel beállítását követi. Windows régiós beállításához az
Excel Fájl → Beállítások → Speciális → Rendszerelválasztók használata opciója
legyen bekapcsolva. Magyar tizedeselválasztóval például 8,8 jelenik meg,
pontot használó környezetben 8.8, ugyanabból a számcellából. A szerver nem
olvassa ki a felhasználó Windows-beállítását, és nem is szükséges ezt átadni.
A korábban letöltött, szöveges cellákat tartalmazó fájlokat újra kell exportálni.

Ellenőrzés: a mentett XLSX visszaolvasása, numerikus cellatípusok, összegezhetőség,
negatív érték, nulla/üres érték és kódszöveg megőrzése. Összesen 49 kapcsolódó
teszt, 391 assertion sikeres. Windows Excelben a tényleges megjelenítés helyi
ellenőrzést igényel; a tesztek az XLSX-ben tárolt típusokat és értékeket vizsgálják.

Ehhez nincs új migráció, Composer install, npm build, kézi feltöltés vagy
szerverkonfiguráció-módosítás. NAS-frissítés csak külön kérésre történik.

Git/NAS a `feature/pricing-module` worktree-ben:

```powershell
git add -- app/Exports/AdminTableExport.php app/Filament/Resources/PricingCalculationRows/Tables/HufRetailCalculationsTable.php tests/Feature/Admin/AdminTableExportTest.php tests/Feature/HufRetailCalculationTest.php docs/huf-retail-pricing.md
git commit -m "Export table decimals as native Excel numbers"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

cPanel csak külön jóváhagyott élesítéskor, az éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

## Előkészítés

1. Legyenek elmentett bekerülési értékek az árprojektben.
2. Az Árlisták törzsben legyen aktív, `Kisker` típusú, `HUF` pénznemű árlista.
3. Az Árképzési paraméterek között ugyanahhoz az árprojekthez legyen aktív
   **Kisker szorzó**, például `4.7`. A globális érték főcsoport vagy modell
   szinten felülírható; a meglévő beszállítói ország szűkítés is támogatott.
   Árlista és pénznem megadása opcionális: a szűkített érték az adott
   árlistára / pénznemre érvényes. Más árlista paraméterét nem alkalmazzuk.
4. A Kerekítési szabályok között legyen aktív **Kisker** szabály. A szokásos
   HUF beállítás: egység `1000`, mód **Legközelebbi**, korrekció `-10`.
   Árlistánként külön szabály adható meg; ez megelőzi a csak pénznemre vagy
   globálisan beállított szabályt. Azonos szinten két aktív szabály hibát ad.

Példa: `460 × 4.7 = 2162 → 2000 − 10 = 1990 HUF`.
A szorzó a bruttó kisker árat képezi; külön áfa-szorzót ebben a lépésben nem alkalmazunk.

## Munkafolyamat

- A gridben látható a bekerülési érték, az alkalmazott szorzó, a kerekítés
  előtti ár, a kalkulált, a manuális és a végleges ár, valamint a státusz.
- A Manuális HUF mező közvetlenül szerkeszthető. Az üres érték visszaállítja
  a kalkulált árat. A manuális módosítás új jóváhagyást igényel.
- A **Kisker szorzó** minden sornál a végleges, kerekítés utáni ár és a
  mentett bekerülési érték hányadosát mutatja, legfeljebb hat tizedesjeggyel.
  Például `1990 / 460 = 4,326087`, manuális árnál `2490 / 460 = 5,413043`.
  Törölt manuális ár / elfogadott új kalkuláció után a kerekített kalkulált árból számol.
  A **Kalkulációs szorzó** külön, bekapcsolható oszlop; a részletek és a tooltip
  is megőrzik az eredeti értéket. Az árképzési paraméter és snapshot nem változik.
- A manuális mező, a kijelzett szorzó és a végleges ár egységes piros lefelé /
  zöld felfelé jelzést kap: az összehasonlítás a kalkulált, **kerekített** árhoz
  történik. Azonos árnál nincs eltérésjelzés. A megtartott jóváhagyott ár szorzója
  újraszámítás után az új bekerülési értékből következik, de az ár nem íródik felül.
- A kijelzett szorzó szerint lehet szűrni, rendezni, és ez az érték kerül Excelbe is.
- A táblázat ikon-, beviteli és akciócellái is kompaktak: a sormagasság a
  szöveghez/beviteli mezőhöz igazodik. A közös stílus a bekerülési táblázatot is érinti.
  A Kisker szorzó oszlop korábbi azonosítója megmarad, így a mentett láthatóság,
  sorrend és oszlopszélesség nem vész el.
- A végleges ár piros lefelé / zöld felfelé nyila jelzi az eltérést a kalkulálttól.
- Újraszámításkor a manuális és már átnézett / jóváhagyott végleges árak megmaradnak.
  Ha releváns bemenet vagy a kalkulált eredmény változik, a **Felülvizsgálandó**
  jelzés bekapcsol, akkor is, ha a kerekített ár változatlan.
- Az **Ár megtartása és jóváhagyása** a korábbi végleges árat hagyja meg.
  A **Kalkulált ár elfogadása** a legutóbbi számított árat teszi véglegessé.
- A Jóváhagyás műveletben átnézett, jóváhagyott, 2. és 3. körös jóváhagyott
  státusz választható. Manuális vagy megtartott ár első jóváhagyásakor a
  **Módosított jóváhagyott** státuszt automatikusan kapja a sor.
- A Részletek táblázatosan mutatja a mentett bemeneteket és a kerekítési
  lépéseket. A snapshot a forrás bekerülési kalkulációt és a legutóbbi
  jóváhagyás adatait is megőrzi.
- A hiányzó szorzó, kerekítési szabály vagy érvénytelen eredmény a
  Kalkulációs hibák között a futás azonosítója alapján visszakereshető.

Az eredmények a `pricing_calculation_rows` táblába kerülnek. A meglévő,
partnerportálon használt `price_list_items` árait nem publikáljuk automatikusan.
A későbbi árlista-publikálás külön lépés lesz.

A grid minden oszlopa szűrhető és rendezhető, Excelbe exportálható;
az oszlopválasztás, sorrend és szélesség felhasználónként megmarad.
A bekerülési és kisker munkafelület beállításai külön tárolódnak.

## Jogosultságok

Az admin **Jogosultságkezelés → Szerepkörök → szerepkör szerkesztése** oldalán
mindkét munkafelület külön engedélyezhető az **Oldalak / Pages** fülön:

- Bekerülési értékek: `View:PricingCostCalculations`.
- HUF kisker árak: `View:PricingHufRetailCalculations`.

A kiválasztott oldaljog mellett az **Erőforrások / Resources → Árkalkulációs
sorok / PricingCalculationRow → View any** (`ViewAny:PricingCalculationRow`)
is szükséges. Közvetlen URL-en is ugyanígy ellenőrizzük a hozzáférést.
Korábban a kisker oldalhoz elég volt a View any: ezt most az oldaljoggal is
ki kell egészíteni a megfelelő szerepkörön. Nem adunk automatikusan új jogot.

| Művelet | Szükséges erőforrásjogok az oldal megtekintési jogain felül |
| --- | --- |
| Lista, szűrés, rendezés, Excel-export | Árkalkulációs sorok: View any |
| Részletek | Árkalkulációs sorok: View |
| Kisker manuális ár és jóváhagyás | Árkalkulációs sorok: Update |
| Bekerülési vagy kisker teljes újraszámítás | Árprojektek: Update; Árkalkulációs sorok: Create + Update |
| Szállítás% / vám% átírása és újraszámítás | Árprojektek: Update; Árkalkulációs sorok: Create + Update; Árparaméterek / PricingParameter: Create + Update |

A paraméterválasztás új, szűkebb szabályt is létrehozhat, ezért itt Create és
Update együtt szükséges. A szerkesztőmezők és akciók a jogosultságokhoz
igazodnak. A szolgáltatások is ellenőrzik a jogokat minden adatírás előtt;
a megerősítés újra ellenőriz, nem csak a szerkesztés megkezdése.
A csak megtekintő szerepkör nem módosíthat paramétert, árat vagy jóváhagyást,
és nem indíthat újraszámítást, általános sor-szerkesztést vagy tömeges törlést.

Nincs új migráció vagy automatikus szerepkör-módosítás. Shield-generálás sem
kell: a két oldal az Oldalak fülön megjelenik; a Shield a kijelölt permission
rekordokat a szerepkör mentésekor létrehozza, ha még hiányoznak. A super_admin
hozzáférése megmarad. A partnerportál jogosultságait nem módosítjuk.

## Tesztelés és telepítés

### Felülvizsgálandó oszlop színei

A HUF kisker táblázatban a Felülvizsgálandó oszlop igaz értéke piros (`danger`),
a hamis értéke zöld (`success`). Az ikonok, az árak és a felülvizsgálat logikája
változatlan. Ehhez nincs új migráció, Composer install, frontend build vagy
kézi fájlfeltöltés.

A színjavítás külön kért kihelyezéséhez, a pricing worktree-ből:

```powershell
git add -- app/Filament/Resources/PricingCalculationRows/Tables/HufRetailCalculationsTable.php tests/Feature/HufRetailCalculationTest.php docs/huf-retail-pricing.md
git commit -m "Show required retail review in red and no review in green"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

cPanel csak külön jóváhagyott élesítéskor, az éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

### Oszloponkénti tizedesbeállítás

A bekerülési, HUF/devizás kisker-, nagyker-, disztribútori és teljes áttekintő
munkafelületek felső **Tizedesjegyek** gombja egységes beállító ablakot nyit.
A kompakt, függőlegesen görgethető táblázat minden sorában balra az oszlop neve,
jobbra a tizedesjegyek számának beviteli mezője látszik. A megadható érték 0–6;
üres mezőnél az Alapértelmezett érvényes. A Mentés bezárja az ablakot és frissíti
a kijelzést. Alapértelmezett választással az eredeti megjelenítés áll vissza: a kisker áraknál
a felesleges záró nullák elmaradnak, a bekerülési táblázat korábbi pontossága megmarad.
A konkrét szám kiválasztása pontosan annyi tizedest jelenít meg, záró nullákkal is.

- Bekerülési oldalon: beszerzési ár, árfolyam, kalkulált, manuális és végleges ár.
- Kisker oldalon: eredeti beszerzési ár, bekerülési érték, kisker szorzó és az
  oszlop fölötti átlag, kalkulációs szorzó, kerekítés előtti, kalkulált és végleges
  kisker ár, cél-beszerzési ár.
- A szerkeszthető kisker manuális ármező, szállítás% és vám% beviteli mezők teljes
  pontosságúak maradnak: egy megjelenítési kerekítés nem írhat vissza más értéket.
  A részletező modal és tooltip eredeti részletes számai nem változnak.

A beállítás a meglévő `admin_ui_preferences` táblában, felhasználónként és
munkafelületenként külön tárolódik (`*_decimal_places`). Újbóli belépéskor is
megmarad, más felhasználó vagy a másik munkafelület beállítását nem befolyásolja.
Nem módosítja az oszlopszélességet, láthatóságot, sorrendet vagy a szűrőket.
A csak megtekintő szerepkör is állíthatja saját megjelenítését; az oldalhoz
szükséges jogosultságot mentéskor is ellenőrizzük.

Az Excel-export ugyanilyen megjelenítési pontosságot kap a kiválasztott
oszlopokon. A számok továbbra is teljes pontosságú numerikus cellák: csak az
invariáns Excel-számformátum (`#,##0`, `#,##0.00` stb.) változik, nem a cella
értéke. A Windows/Excel tizedeselválasztója és a szöveges kódok megmaradnak.
Az Alapértelmezett opciónál a korábbi exportformátum marad.
Számítás, jóváhagyás, eltérésjelzés, keresés és rendezés a tényleges, nem a
kijelzéshez kerekített értékek alapján működik.

Ellenőrzés: 75 kapcsolódó teszt, 647 assertion sikeres. A mentett XLSX-et is
visszaolvastuk, numerikus cellatípusokkal, pontos értékekkel és kiválasztott
számformátumokkal. A sok Livewire-modal teszt futtatásához a CLI-parancsban
ideiglenes `-d memory_limit=256M` kapcsolót használunk; nincs php.ini/.env vagy
szerver-memóriabeállítás módosítás.

Nincs új migráció, Composer install, frontend build, kézi feltöltés vagy
szerepkör-módosítás. A jelenlegi, még helyi felülvizsgálati színjavítással és tömeges jóváhagyással együtt
kihelyezhető a pricing worktree-ből:

```powershell
git add -- app/Exports/AdminTableExport.php app/Filament/Pages/PricingCostCalculations.php app/Filament/Pages/PricingHufRetailCalculations.php app/Filament/Resources/PricingCalculationRows/Tables/HufRetailCalculationsTable.php app/Filament/Support/AdminResourceTable.php app/Filament/Support/Concerns/HasPricingTablePreferences.php app/Services/Pricing/RetailPriceReviewService.php resources/views/filament/pages/pricing-cost-calculations.blade.php tests/Feature/PricingDecimalPreferencesTest.php tests/Feature/Admin/AdminAuthorizationTest.php tests/Feature/Admin/AdminTableExportTest.php tests/Feature/HufRetailCalculationTest.php tests/Frontend/column-manager-close.test.mjs docs/huf-retail-pricing.md
git commit -m "Add bulk retail approval, decimal preferences and column manager closing"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

cPanel csak külön jóváhagyott élesítéskor, az éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

### Oszlopkezelő bezárása az alkalmazás után

A jelenlegi oszlopválasztó/rendező legördülő panel (`ColumnManagerLayout::Dropdown`),
nem normál Filament-akció modal. A korábbi 100 ms-os, bármely látható modal-bezáró
gombra kattintó kód ezért nem tudta bezárni, és nem célzottan kezelte a felületet.
Ezt eltávolítottuk. A közös `AdminResourceTable` konfiguráció Apply gombja most
megvárja a Filament oszlopkezelő mentési műveletét, és csak hibamentes eredmény
után zárja be a saját legördülő paneljét. Hiba esetén nyitva marad, a beállítás
újrapróbálható. A meglévő oszlopszélesség/morph/resize figyelés megmarad.
Ez az összes, közös konfigurációval készült admin táblázatra érvényes.

Ellenőrzés: 4 admin-menü/oszlopkezelő teszt, 14 assertion sikeres. A JavaScript
regressziós teszt a telepített Filament oszlopkezelő és dropdown implementációját
használja, mockolt szervermentéssel. Igazolja a mentés megvárását, a hibánál
nyitva maradást és a sikeres újrapróbálás utáni bezárást.
Node.js elérhető fejlesztői környezetben: `node tests/Frontend/column-manager-close.test.mjs`.
A teszt a beépített JavaScript-futtatókörnyezetben is futtatható; a NAS-ra nincs
szükség Node.js-re, nincs új frontend asset vagy build. Az alkalmazás vendor
fájljait nem módosítottuk.

### HUF kisker árak tömeges átnézése/jóváhagyása

A sor elején található jelölőnégyzettel több ár választható ki. A fejlécben
az aktuális oldal összes sora kijelölhető; a Filament összes kijelölése funkciója
az aktuális szűrés összes oldalára is kiterjeszti a kijelölést. Egyes sorok
visszavonhatók, vagy az egész kijelölés törölhető. Szűrőváltáskor a kijelölés törlődik.
A lezárt/inaktív árprojekt sorai nem jelölhetők ki.

A **Kijelölt árak jóváhagyása** gomb megerősítő ablakot nyit, amelyben a szint:
Átnézett ár / Jóváhagyott ár / 2. körös / 3. körös jóváhagyott.
Minden kijelölt sor **aktuális végleges ára** marad meg; a manuális vagy megtartott
árat nem cseréljük a kalkuláltra. Az alap Jóváhagyott szint manuális/megtartott árnál
Módosított jóváhagyott státuszt eredményez. A jóváhagyó és a bemeneti snapshot
soronként mentődik, az élő árlisták nem változnak.

Ugyanaz az `Update:PricingCalculationRow` jogosultság kell, mint az egyedi
művelethez, a munkafelület saját megtekintési joga és a sorok ViewAny joga mellett.
Csak megtekintőnek a tömeges gomb és a kijelölés nem látszik. Az akció az oldalhoz
való hozzáférést, a szolgáltatás minden sor módosítási jogát mentéskor ismét ellenőrzi.
Hamisított bekerülési/EUR sorazonosító nem kerülhet a HUF kisker akcióba.

Elavult kalkuláció, hiányzó sor/projekt, lezárt/inaktív projekt vagy időközben
megvont sorjogosultság esetén a sort kihagyjuk. Az összesítés megmutatja a sikeres
és kihagyott sorok számát, valamint a kihagyás okait. Elavult kalkulációt előbb
újra kell számítani. Sikeres futás után a kijelölés törlődik.
Váratlan rendszer/adatbázishibánál a teljes művelet tranzakciója visszagördül;
nem marad félbehagyott tömeges jóváhagyás.

Ellenőrzés: 11 tömeges jóváhagyási teszt, 97 assertion sikeres, beleértve a több
lapos szűrt kijelölést, kihagyást, jogosultság-visszavonást és tranzakciós visszaállást.
Az összes jelenlegi változtatás teljes tesztfutása: 130 teszt, 891 assertion;
128 sikeres, a két korábbról ismert admin-resource darabszám-elvárás hibázik
(30 helyett 32, illetve 31). Új teszthiba nincs. A Pint és a JavaScript
oszlopkezelő-regressziós teszt is sikeres.
Nincs új migráció, Composer install, npm build, kézi feltöltés vagy Shield-generálás.
Kihelyezéskor csak cache-törlés és újraépítés szükséges; a fenti Git/NAS és
cPanel parancsok az összes jelenlegi helyi változtatást együtt tartalmazzák.

### Értékoszlopok jobbra igazítása

A Bekerülési értékek, a HUF kisker árak és az általános árkalkulációs lista
számoszlopai jobbra igazítottak: árak, árfolyam, százalékok, szorzók és
vizsgált árak darabszáma. A fejléc és a szerkeszthető beviteli mező is követi
az igazítást. A modell-/beszállítókód, pénznem és más szöveges mezők változatlanok.
Az igazítást a Filament natív oszlopkonfigurációja kezeli; megmarad a mentett
oszlopszélesség, sorrend, tizedesbeállítás és eltérésjelzés. Számítás, adat és
Excel-export nem változik. A regressziós teszt a ténylegesen renderelt fejléceket
és beviteli mezőket is ellenőrzi.

Ellenőrzés: 87 kapcsolódó teszt, 813 assertion sikeres; Pint és `git diff --check`
hibamentes. A változás egyelőre csak helyi, külön NAS-kihelyezési kérésre vár.

Ehhez nincs új migráció, Composer install, npm build, kézi feltöltés,
új jogosultság vagy .env módosítás. Kihelyezés után cache-frissítés szükséges.

Git/NAS a `feature/pricing-module` worktree-ben, külön kihelyezési kérésre:

```powershell
git add -- app/Filament/Support/AdminResourceTable.php tests/Feature/PricingDecimalPreferencesTest.php docs/huf-retail-pricing.md
git commit -m "Right align pricing values, headers and editable inputs"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

cPanel csak külön jóváhagyott élesítéskor, az éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

### Árlista-műveletek adatforgalma és teljesítménye

Az első optimalizálás nem változtat a lapméreten, az árakon, a szűréseken,
az oszlopokon vagy a jóváhagyási szabályokon. A manuális ár és a rendezés a
teljes listát frissíti, hogy a sorrend, az átlag, a státusz és a színezés helyes maradjon.

A 100 soros, helyi SQLite/Livewire tesztben a válasz méretének döntő része
a teljes táblázat HTML-je, nem a Livewire-állapot. Szintetikus adatokkal mértünk,
nem a NAS üzleti adatain módosítottunk:

| Művelet | Válasz tömörítés nélkül | Gzip 5 becslés |
| --- | ---: | ---: |
| Manuális kiskerár módosítása | 3 347 718 bájt | kb. 87 700 bájt |
| Ár szerinti rendezés | 3 347 877 bájt | kb. 86 700 bájt |
| Jóváhagyó ablak megnyitása | 22 898 bájt | kb. 4 100 bájt |
| Oszlopszélesség mentése, korábban | 3 343 916 bájt | kb. 85 800 bájt |
| Oszlopszélesség mentése, javítás után | 6 295 bájt | kb. 1 230 bájt |

A tömörített méretek az alkalmazás válaszának helyi `gzencode(..., 5)` méréséből
származnak; nem élő Nginx-válaszok. A NAS nyilvános login GET ellenőrzésekor,
`Accept-Encoding: gzip` kérés mellett nem érkezett `Content-Encoding` fejléc.
Az élő, hitelesített árlista POST-ot külön a böngésző Network nézetében kell
ellenőrizni kihelyezés után. A pontos méret az oszlopoktól, soroktól és adatoktól függ.

Az oszlopszélesség mentése és visszaállítása most csak a felhasználói
beállítást menti. A böngésző már elvégezte a méretezést, ezért nem küldjük újra
a táblázatot. A Filament natív részleges-render hookját használjuk, nem globális
`skipRender()`-t: az ugyanabba a kérésbe csomagolt ármódosítás vagy oszlopválasztás
továbbra is teljes, helyes frissítést kap. A rejtett/újrarendezett oszlopok és
a következő belépéskor visszatöltött szélességek változatlanul működnek.
Az önálló szélességmentés helyi mért ideje kb. 0,87 s-ról 0,04 s-ra csökkent;
ez nem NAS-teljesítménygarancia.

Ellenőrzés: a teljes csomag 136 tesztje / 1003 assertionje közül 134 teszt sikeres;
csak a két korábbról ismert admin-resource darabszám-elvárás hibázik (32/31 helyett 30).
Új hiba nincs. A 100 soros payload-teszt, a mentett szélességek és a csomagolt
kérések tesztjei sikeresek; gzip-dekódolás után a válasz bájtra azonos.
Pint, `git diff --check`, a telepítő PowerShell és beágyazott PHP szintaxisa hibamentes.
Az Nginx runtime `nginx -t` és az élő gzip POST ellenőrzése még üzemeltetői lépés.

Az Nginx-konfiguráció előkészíti a gzip tömörítést a HTML/JSON és szöveges
assetek számára. Ez a rendezés és ármódosítás hálózati forgalmát is jelentősen
csökkenti, de nem szünteti meg a szerveroldali HTML-renderelés költségét.
A képek és XLSX-exportok bináris típusa nincs a gzip típuslistában.
A `Vary: Accept-Encoding` fejléc és a proxy mögötti privát/no-cache válaszok kezelése
az [Nginx hivatalos gzip-beállításait](https://nginx.org/en/docs/http/ngx_http_gzip_module.html)
követi. HTTPS-élesítésnél a szolgáltatóval a dokumentációban említett BREACH-kockázatot
is ellenőrizni kell; a cPanel konfigurációját nem módosítjuk automatikusan.

Fontos: a projekt Git-frissítése **nem feltétlenül frissíti** a NAS Nginx-be
csatolt konfigurációs fájlt. A runtime mount azonosítása, a beállítások átvitele,
`nginx -t`, reload és a tömörítés élő ellenőrzése külön szükséges; részletek a
`docs/nas-deployment.md` Teljesítmény és HTTP-tömörítés részében. A jelenlegi
`preorder-admin artisan` jogosultság önmagában erre nem elég. A közvetlen,
csak olvasásos Docker-inspect próbára a NAS jelszót kért, ezért a mountot és
a konfiguráció szintaxisát élőben még nem ellenőriztük.

Nincs új migráció, Composer install, npm build, ár-újraszámítás, Shield-generálás
vagy .env módosítás. Az alkalmazáshoz cache-frissítés kell. Kézi beavatkozás:
a NAS host-mounted Nginx-konfiguráció frissítése és újratöltése; az app-only
univerzális telepítő külön `NGINX ACTION REQUIRED` jelzést ad, ha ez a fájl változott.

Git/NAS a `feature/pricing-module` worktree-ben, külön kért kihelyezéshez:

```powershell
git add -- app/Filament/Support/Concerns/HasPricingTablePreferences.php infrastructure/docker/nginx/default.conf infrastructure/scripts/deploy-nas.ps1 tests/Feature/PricingDecimalPreferencesTest.php tests/Feature/HufRetailCalculationTest.php tests/Feature/PricingPayloadPerformanceTest.php docs/huf-retail-pricing.md docs/nas-deployment.md
git commit -m "Avoid layout rerenders and prepare compressed Livewire responses"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

cPanel csak külön jóváhagyott élesítéskor, az éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

A cPanel webszerver tömörítését külön a tárhelyszolgáltatóval kell egyeztetni.
A NAS Nginx-konfigurációját nem másoljuk át az éles tárhelyre.

### Kalkulációs modul telepítése

A helyi vendor könyvtár közös junctionja mellett is a helyes worktree-t teszteli:

```powershell
php -d extension=pdo_sqlite -d extension=sqlite3 infrastructure/scripts/test-worktree.php tests/Feature/HufRetailCalculationTest.php tests/Feature/DatabaseMigrationTest.php
```

Új migráció szükséges: `2026_10_12_130000_add_retail_inputs_to_pricing_calculation_rows`.
Composer install, npm build és kézi assetfeltöltés nem szükséges.
Az árprojekt szorzóit és kerekítési szabályait a felületen kell beállítani,
meglévő paramétert nem írunk felül alapértelmezett adatokkal.

Commit/push a `feature/pricing-module` worktree-ben, csak a módosítás fájljaival:

```powershell
git add -- app/Filament/Pages/PricingCostCalculations.php app/Filament/Pages/PricingHufRetailCalculations.php app/Filament/Resources/PricingCalculationRows app/Filament/Resources/PricingProjects/Pages app/Filament/Support/Actions/CalculateHufRetailAction.php app/Filament/Support/Concerns/HasPricingTablePreferences.php app/Models/PricingCalculationRow.php app/Services/Pricing database/migrations/2026_10_12_130000_add_retail_inputs_to_pricing_calculation_rows.php resources/views/filament/pages/pricing-cost-calculations.blade.php resources/views/filament/pricing/retail-calculation-details.blade.php tests/Feature/HufRetailCalculationTest.php tests/Feature/DatabaseMigrationTest.php infrastructure/scripts/test-worktree.php docs/huf-retail-pricing.md
git commit -m "Add HUF retail price calculation and review workspace"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

A NAS-frissítő script elvégzi a migrációt, majd a gyorsítótár újraépítését.
Ez a mellékág fejlesztői funkciója; jelenleg nincs cPanel-telepítés.
Későbbi, külön jóváhagyott élesítéskor az éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan migrate --force
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

## Beszállítói oszlopok, alku-célár és átlagos szorzó

### Előző évi beszerzési ár a teljes áráttekintésben

A teljes áttekintésben **Előző évi beszerzési ár** is megjeleníthető, az eredeti
pénznem kódjával együtt; a pénznem külön, alapból kikapcsolt oszlopként is elérhető.
Forrása a párosított előző szezonbeli modell beszerzésiártörzsének legolcsóbb aktív
ajánlata, az előző azonos típusú szezon árfolyamain összehasonlítva, ugyanúgy, mint
a HUF kisker oldalon. A kézi párosítást és az azonos színkódot figyelembe veszi;
modellajánlat minden színre érvényes lehet. Hiányzó/nem egyértelmű pár vagy nem
összehasonlítható vegyes pénznemű ajánlatok esetén üres marad, nem nulla.
Rendezhető, kereshető, tizedesjegyei állíthatók és Excelbe valódi számként kerül.
A jelenlegi beszerzési ár továbbra is a kalkuláció eredeti **Beszerzési ár** mezője;
külön aktuális-törzsár oszloppárt itt nem adunk hozzá. Az oszlop megtekintése nem
módosít párosítást, beszerzési árat, kalkulációt vagy jóváhagyást.

### Cél beszerzési ár a teljes áráttekintésben

A **Teljes áráttekintés** a projekt minden HUF kiskerárlistájához külön
**Cél beszerzési ár** oszlopot kínál, ugyanazzal a számítással, mint a HUF
kiskeráras munkalap. A célár a megfelelő projekt/modell/szín/árlista mentett
kiskerárából származik, nem az áttekintés alapjául szolgáló bekerülési sorból.
A csökkentendő beszerzési ár piros; felfelé nem emeljük az eredeti árat.
Hiányzó kiskerár vagy beszerzési adat üresen marad, nem helyettesítjük más
árlista, szín vagy projekt adatával.

A célár rendezhető, oszloponként kereshető, elrejthető és Excelbe numerikus
értékként exportálható. A tizedesjegyek a szokásos felhasználói beállításban
változtathatók (alapból legfeljebb négy). A cellában a mentett beszerzés
pénznemkódja is szerepel. Ennek külön, alapból rejtett oszlopa is elérhető és
bekerül az Excel-exportba; ezért egy későbbi bekerülésiérték-változás esetén
sem lehet összekeverni a régi kiskerkalkuláció és az új beszerzés pénznemét.
Az áttekintés örökölt termékenkénti munkalapján is ugyanígy elérhető.

### HUF kiskeráras lista

#### Beszerzési árak szezonok közötti összehasonlítása

A HUF kiskeráras listában két további, alapból látható oszlop van:

- **Előző évi beszerzési ár**: ugyanannak az előző azonos típusú szezonnak
  (W27 → W26, S27 → S26) a párosított termékéből, mint az előző kiskerár.
  Az automatikus névpárosítás, a kézi termékválasztás és a „nincs pár” mód
  egyaránt érvényes. A forrás a `product_purchase_prices` törzs, nem egy
  korábbi kalkuláció. Csak aktív, nem negatív ajánlat választható.
  Több pénznem esetén a **korábbi szezon aktív árfolyamain** HUF-ra átszámított
  legolcsóbb ajánlat nyer; szállítás és vám nélkül. A listában az eredeti
  beszerzési ár és annak pénzneme látszik. Azonos HUF-értéknél a kisebb
  beszerzésiár-rekordazonosító dönt, így az ár és a pénznem mindig összetartozik.
- **Aktuális szezon beszerzési ára**: a HUF kalkulációhoz kiválasztott
  beszerzésiár-rekord jelenlegi, aktív törzsértéke. Nem választ új ajánlatot,
  és nem indít újraszámítást. Ha a kiválasztott ajánlat már inaktív, hiányzik,
  vagy nem a sor termékéhez/színéhez tartozik, az érték üres.

Az eddigi **Eredeti besz. ár** a kalkulációban mentett pillanatkép marad;
ezért a későbbi törzsmódosítás eltérése visszanézhető. A két új oszlop
kereshető, rendezhető, elrejthető, tizedesjegyei külön állíthatók. Az
Excel-export numerikus árat és külön, a listában alapból rejtett pénznemkódot
tartalmaz, nem pénznemmel összefűzött szöveget.

Modellszintű korábbi ajánlat minden színhez illeszkedik; színár csak azonos
színkódhoz választható. Más szín, más szezon vagy nem egyértelmű termékpár
árát nem helyettesítjük be. Ha az ajánlatok egyetlen pénznemben vannak,
azok árfolyam nélkül is összehasonlíthatók. Vegyes pénznem és hiányzó/inaktív/
nem pozitív korábbi árfolyam esetén nincs találgatás: az előző ár üres marad,
amíg a szükséges árfolyamot nem pótolják. A HUF árfolyama mindig 1.

Az oszlopok lekérdezéses vetületek; nem keletkezik tárolt másolat és nem kell
új migráció. A megjelenítés, a szűrés és a rendezés ugyanazt az ajánlatot
használja, soronkénti külön adatbázis-lekérdezések nélkül.

- Az oszlopválasztóban elérhető **Beszállító kód** (`erp_partner_code`),
  **Beszállító neve**, **Eredeti besz. ár** és **Besz. pénznem**.
  Ezek az adott kalkulációhoz kiválasztott beszerzési ár beszállítóját/pénznemét mutatják.
  Rendezhetők, szűrhetők és Excelbe exportálhatók.
- A **Cél besz. ár** a beszerzési ár pénznemében jelenik meg.
  Manuális vagy tudatosan megtartott árnál az arányos költségmodell szerinti képlet:

  `cél besz. ár = eredeti besz. ár × végleges kisker ár / (bekerülési HUF × kalkulációs szorzó)`

  Az eredetit meghaladó célt az eredetire korlátozzuk. Csökkentés esetén piros a cella.
  Négy tizedesre lefelé kerekítünk: ez a beszerzési ár tárolható pontossága,
  és így a célár nem csökkenti az elérhető szorzót a beállított érték alá.
  Manuális/megtartott ár nélkül az eredeti beszerzési ár marad, még akkor is,
  ha a kisker kerekítés lefelé térítette el az effektív szorzót.
  Hiányzó adatnál `-` jelenik meg; nem írunk semmit a beszerzési ártörzsbe.
- A **Kisker szorzó** fejlécében **Átlag** látszik: a szűrt sorok
  `végleges kisker ár / bekerülési érték` szorzóinak **számtani átlaga**.
  Nem `összes ár / összes bekerülési érték`, nem mennyiséggel súlyozott átlag,
  és nem csak a megjelenített lap átlaga. A pozitív bekerülési érték nélküli sorok kimaradnak.
  Keresés, egyedi oszlopszűrés, árprojekt/árlista szűrés és manuális ármódosítás után frissül.
  Minden szűrt modell/szín/árlista kalkulációs sor egyenlő súllyal szerepel benne.
- A kalkulációs szorzó továbbra is megmarad külön, bekapcsolható oszlopként.
  A fő szorzó ezért a kerekítés hatását manuális ár nélkül is megmutatja.
  A meglévő oszlopazonosító és mentett szélesség/sorrend megmarad.

Ehhez és a felülvizsgálati javításhoz nincs új migráció, Composer install,
frontend build, kézi assetfeltöltés vagy .env/jogosultság-módosítás.
A korábbi hibás jóváhagyások ellenőrzéséhez telepítés után az érintett projektben
egyszer HUF kisker-újraszámítás szükséges, az árak megőrzésével.

A két változtatás együttes Git/NAS-telepítése a pricing worktree-ben:

```powershell
git add -- app/Models/PricingCalculationRow.php app/Filament/Pages/PricingHufRetailCalculations.php app/Filament/Resources/PricingCalculationRows/Tables/HufRetailCalculationsTable.php app/Filament/Support/AdminResourceTable.php app/Services/Pricing/RetailCalculationDependencyService.php app/Services/Pricing/CostCalculationService.php app/Services/Pricing/HufRetailCalculationService.php app/Services/Pricing/HufRetailCalculator.php app/Services/Pricing/RetailPriceReviewService.php resources/views/filament/pages/pricing-cost-calculations.blade.php resources/views/filament/pricing/retail-calculation-details.blade.php tests/Feature/HufRetailCalculationTest.php docs/huf-retail-pricing.md
git commit -m "Review changed retail inputs and add procurement pricing insights"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

Külön jóváhagyott cPanel-élesítéskor, éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

## Bekerülési változások és jóváhagyások felülvizsgálata

- A bekerülési sor releváns adatainak mentett változása automatikusan jelöli a
  hozzá tartozó meglévő HUF kisker sorokat. Az árprojekt, termék és szín alapján
  minden érintett árlistára érvényes; más terméket/színt/projektet nem érint.
- Figyelt adatok: végleges bekerülési érték, beszerzési ár, árfolyam, szállítási
  és vám százalék, kiválasztott beszerzési ár/beszállító/pénznem és a forrás azonosítói.
  Nem elég az updated_at vagy a snapshot időbélyegének változása; változatlan
  újraszámítás, átnevezés és önmagában a jelöltek számának változása nem jelöl.
- A jelölés nem változtatja meg a manuális/végleges árat, a státuszt vagy a
  korábbi jóváhagyás snapshotját. Nem indít automatikusan teljes kisker-újraszámítást.
  A bekerülési mentés és az automatikus jelölés a kalkulációs tranzakció része.
- A következő HUF kisker-újraszámítás a bekerülési és kisker bemeneteket,
  szorzót és a kerekítési szabályt is összehasonlítja, nem csak a kerekített árat.
  A legutóbbi jóváhagyás bemenetei is megmaradnak összehasonlítási alapnak.
  A manuális/jóváhagyott ár mindaddig megmarad, amíg a felhasználó dönt.
- Elavult kalkulációt nem lehet jóváhagyni, elfogadni vagy manuális átírással
  érvényessé tenni. A felület figyelmeztet, hogy előbb HUF kisker-újraszámítás szükséges.
  A jelzés csak az aktuális kalkuláció átnézése/jóváhagyása vagy tudatos ármódosítása
  után kapcsol ki. Még nem átnézett, nem felülírt kalkulált sornál a friss újraszámítás
  önmagában megszünteti a jelzést.
- Kisker szorzó/kerekítési szabály szerkesztése után továbbra is futtatni kell
  a HUF újraszámítást; az új feltétel változatlan kerekített eredménynél is jelez.

A korábbi hibával érintett soroknál a kihelyezés után **egyszer futtasd a HUF
kisker árak újraszámítását** az érintett árprojektben. Az eredmények a korábbi
jóváhagyási bemenetekkel is összevetődnek, az árakat nem írjuk felül automatikusan.
Régi jóváhagyásnál csak a korábban elmentett bemenetek állíthatók helyre; új
jóváhagyásnál a másolt bekerülési bemeneteket is külön megőrizzük a snapshotban.

Ehhez a javításhoz **nem kell új migráció, Composer install, frontend build,
kézi feltöltés, .env módosítás vagy Shield-generálás**.

Git/NAS a `feature/pricing-module` worktree-ben:

```powershell
git add -- app/Models/PricingCalculationRow.php app/Services/Pricing/RetailCalculationDependencyService.php app/Services/Pricing/CostCalculationService.php app/Services/Pricing/HufRetailCalculationService.php app/Services/Pricing/HufRetailCalculator.php app/Services/Pricing/RetailPriceReviewService.php app/Filament/Resources/PricingCalculationRows/Tables/HufRetailCalculationsTable.php resources/views/filament/pricing/retail-calculation-details.blade.php tests/Feature/HufRetailCalculationTest.php docs/huf-retail-pricing.md
git commit -m "Flag retail prices for review when calculation inputs change"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

cPanel csak külön jóváhagyott élesítéskor, az éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```

## Kompakt sorok és manuális szorzó frissítésének telepítése

Ehhez a megjelenítési frissítéshez **nem kell migráció**, Composer install,
frontend build, kézi feltöltés, új jogosultság vagy .env módosítás.
A megjelenített szorzó számított adat, nem új adatbázismező.

Ellenőrzés: 29 kapcsolódó teszt, 224 assertion sikeres. A teljes csomagból
68/70 teszt sikeres; a két korábbról ismert admin-resource darabszám-elvárás hibázik.
A valódi Filament táblázat helyi böngészős megjelenítésében a sorok kb. 57 px-ről
29 px-re csökkentek, a beviteli mező 24 px magas. A világos/sötét témát és a
piros/zöld nyilakat ellenőriztük.

A `feature/pricing-module` worktree-ben:

```powershell
git add -- app/Models/PricingCalculationRow.php app/Filament/Pages/PricingHufRetailCalculations.php app/Filament/Resources/PricingCalculationRows/Tables/HufRetailCalculationsTable.php app/Filament/Support/AdminResourceTable.php resources/views/filament/pages/pricing-cost-calculations.blade.php resources/views/filament/pricing/retail-calculation-details.blade.php tests/Feature/HufRetailCalculationTest.php docs/huf-retail-pricing.md
git commit -m "Compact retail rows and show manual price multiplier"
git push origin feature/pricing-module
powershell.exe -NoProfile -File .\infrastructure\scripts\deploy-nas.ps1
```

cPanelen csak későbbi, külön jóváhagyott élesítéskor, az éles ágba integrálás után:

```bash
git pull --ff-only
/opt/alt/php83/usr/bin/php artisan optimize:clear
/opt/alt/php83/usr/bin/php artisan optimize
```
