# Katalógusfeldolgozás

Admin menüpont: **Törzsadatok → Katalógus feldolgozása** (`/admin/catalog-processing`).
Négy feldolgozási művelet és egy automatikus, háttérben futó modellkód-ellenőrzés. Nincs OCR, felhős AI vagy
katalógus/kép feltöltése külső szolgáltatásba. Digitális, szöveges PDF szükséges.

## Használat

1. A Katalógusok törzsben legyen meg a szezon, márka és rendelőlaptípus szerinti
   katalógus. Ellenőrizni kell az oldaleltolást: a `products.catalog_page` plusz
   `catalogs.page_offset` a fizikai PDF-oldalszám (1-től).
2. Új munkamenetnél válassza ki a katalógust, töltse fel a PDF-et, és opcionálisan
   a JPEG/PNG/WebP termékfotókat ZIP-ben vagy mappaválasztással.
   Nagy képmennyiséghez a ZIP ajánlott. A mappaválasztás böngészőtámogatás- és
   PHP `max_file_uploads`-függő; hiányos feltöltést a fájldarabszám ellenőrzése elutasít.
   A ZIP-ben lévő Windows `thumb.db`, `Thumbs.db` és `desktop.ini` fájlokat kihagyjuk;
   veszélyes útvonalat vagy más nem támogatott fájlt továbbra is elutasítunk, a fájlnév megjelölésével.
   Feltöltés után automatikusan indul a modellkód-ellenőrzés. A kiválasztott szezon,
   márka és rendelőlaptípus törzsbeli kódjainak minden PDF-előfordulását számolja,
   az azonos oldalon lévő ismétléseket is. Kódonként megmutatja a modelltörzs nevét,
   az előfordulások számát és a fizikai PDF-oldalakat. A normalizálás miatt ütköző
   törzsbeli kódokat is jelzi. Az ismeretlen, törzsben nem szereplő PDF-kódokat nem
   ismeri fel automatikusan. A többszöri megjelenés figyelmeztetés: lehet szándékos,
   nem feltétlenül katalógushiba. Az ellenőrzés külön újraindítható a 0. művelettel.
3. Válasszon feldolgozási műveletet. A munkamenet és futás később is megnyitható.
   A várakozó/futó feladat státusza 4 másodpercenként frissül; az oldal elhagyható.
4. Nézze át a javaslatokat. Az előnézet nem módosít törzset és nem kapcsol át
   katalógust. A kijelölés kezdetben üres, de minden státuszú sorhoz van jelölőnégyzet.
   A táblázat fejlécében lévő négyzet csak az aktuális oldalon megjelenített sorokat
   jelöli/törli; a többi oldal kijelölését megtartja. Részleges kijelölést is mutat.
   A „Minden szűrt alkalmazható javaslat kijelölése” gomb ezzel szemben az összes
   találati oldal alkalmazható javaslatait jelöli.
5. A megerősítő ablak megmutatja az alkalmazható és kihagyott kijelölt sorok számát.
   A már alkalmazott, visszavont, hibás és cél nélküli sorokat a kijelölés önmagában
   nem teszi újra alkalmazhatóvá. A fotók soronkénti **Alkalmazás** gombja csak az adott
   javaslatot erősíti meg, a többi kijelölést nem cseréli le. A „Nincs biztos találat”
   állapotú, érvényes modell–szín célú javaslat soronként és tömegesen is alkalmazható,
   külön figyelmeztetéssel. Hiányzó modell/szín esetén előbb a javaslatot kell javítani.
   A megerősítő ablak után a kijelölt változások alkalmazása is háttérben fut.
   A sárga folyamatjelzés alatt még ne ellenőrizze a törzset. A zöld befejezési
   üzenet mutatja, hány tétel frissült és hány alkalmazható javaslat maradt.
   Részleges alkalmazás után a többi sor továbbra is kijelölhető; a korábbi verzió
   által idő előtt lezárt részleges futásokat is lehet folytatni. Az egyes mentési
   körök felhasználóval, időponttal és tételazonosítókkal a futásnaplóba kerülnek.
   A „Jelenlegi érték” oszlop továbbra is az előnézetkori állapotot mutatja.

### 1. Fotók párosítása és átnevezése

- A fájlnévben egyértelműen szereplő törzsbeli modellkód az elsődleges: a kód
  kötőjellel és nélküle, a fájlnév részeként is felismerhető. A fájlnévből
  azonosított modell előre ki van választva, külön **Modell azonosított** jelzéssel.
  Ha a modell színneve vagy színkódja is egyértelmű, külön **Szín azonosított**
  jelzés jelenik meg. A képi hasonlóság ezeket nem írja felül. Csak modellkód
  esetén a színt kézzel kell kiválasztani; a kapcsolódó képi jelöltek az adott
  modellre szűkülnek. Több illeszkedő modell vagy szín nem minősül biztos adatnak.
  Ha csak egyértelmű színnév szerepel a fájlnévben, a képi jelöltek erre a színre
  szűkülnek; ez önmagában nem jelenti a modell biztos felismerését. Önálló
  színkódot csak ismert modell mellett értelmezünk, mert modellenként eltérhet.
- A lista keresője fájlnév-, modellkód- és terméknévtöredékre szűr. A keresés
  mezőelhagyásra vagy Enterre frissül. Az oldalméret 25, 50 vagy 100 találat;
  a kijelölés ugyanazt a szűrést követi, nem csak az aktuális találati oldalt.
- A felismerés a fájlnév `_`-rel elválasztott részeit külön is ellenőrzi:
  a kötőjelek és szóközök nélküli modellkódot vagy modellnevet tartalmazó rész
  is találat lehet, például `IMG_prefixEMIRO-W27front_BLACK_01.jpg`.
  Egyértelmű modellkód esetén az elsőbbséget élvez a névvel szemben; ennek
  hiányában a szezon nélküli kód is elfogadható: például a `T03125_E_KHAKI.jpg`
  a `T03125W27` modellre illeszkedik. Csak a kód végén lévő `W`/`S` + két számjegy
  szezonutótagot hagyjuk el, és csak akkor biztos a találat, ha az adott katalógus
  szezon/márka/rendelőlaptípus szerint szűrt termékei között egyetlen modellre
  illeszkedik. A teljes kód az elsődleges; az azonos rövid kódú modellek ütközése
  nem dönthető el automatikusan, modellnév alapján sem. Kifejezetten más szezont
  tartalmazó vagy egy hosszabb kód részét képező rövidítést nem fogadunk el.
  A név csak kódtalálat hiányában használható. Több azonos nevű modellnél
  nem választ önkényesen. Az új felismeréshez az 1. művelettel új fotóelőnézet
  indítható ugyanabból a feltöltésből; régi javaslatot nem írunk felül automatikusan.
- A kereső az új célfájl nevére és a szín kódjára/nevére is keres. Enter,
  mezőelhagyás vagy a **Keresés** gomb a legutóbb beírt értéket alkalmazza.
  A **Rendezés** és **Irány** választó a teljes szűrt listát rendezi (nem csak
  az aktuális oldalt): eredeti sorrend, fájlnév, modellkód, modellnév, szín, állapot.
  A megfelelő oszlopfejlécre kattintva is váltható a rendezés.
- Már alkalmazott fotónál a **Hozzárendelés módosítása** gomb használható
  `Process:Catalog` és `Apply:Catalog` jogosultsággal, a szükséges képtörzs-jogokkal.
  Modell, szín és képsorszám választható; külön checkboxos megerősítés kell.
  Foglalt célpozíciót és közben megváltozott képet/hivatkozást nem ír felül.
  Ha a kép már törzsbeli hivatkozásként is szerepelt, a linket átvezeti az új
  modellhez; a korábban lecserélt eredeti képhivatkozást visszaállítja, ha van
  ellenőrizhető előzménye. Más képpozíciók változatlanok. Ha még csak a fotócsomag
  volt alkalmazva, a törzshöz továbbra is a 4. művelet szükséges.
  Az eredeti párosítás **Új hozzárendeléssel felváltva** státuszban marad meg,
  az új alkalmazott sor és a képhivatkozás-módosítás naplója felhasználóval,
  időponttal rögzül. A régi fizikai képet nem törli. A már közzétett, ellenőrizhető
  képből a privát munkafájlok takarítása után is elvégezhető az áthelyezés.
- A **Kép nélküli termékek** listába a munkamenet szezon/márka/rendelőlaptípus
  hatókörének hiányzó **modell–szín párjai** kerülnek. Egy modell minden hiányzó
  színnel külön sor; meglévő más szín nem rejti el az egész modellt.
  A párhoz nincs az aktuális fotófutásban javaslat és aktív, nem üres törzsbeli
  képhivatkozás sem. Visszavont és új hozzárendeléssel felváltott javaslat nem számít
  képnek. A meglévő törzsbeli képeket ez nem törli. A keresés modellkódra, névre,
  színkódra és színnévre is szűr.
  A **Kép keresése** ablak a sor színét előre kiválasztja, de módosítható.
  A gyenge, meg nem erősített képi javaslat is szabad; a biztos fájlnévpárosítás,
  a kézzel mentett vagy már alkalmazott kép nem választható újra.
  A galéria fájlnévtöredékre kereshető és lapozható. A mentés naplózott javaslat,
  nem azonnali törzsfrissítés, és a következő szabad képsorszámot kapja.
- A képválasztó mellett a feltöltött PDF releváns oldala látható, nagyítható.
  Az oldalkép felül rögzített, a szabad képek listája külön görgethető; keskeny
  képernyőn kisebb, felül tartott katalóguskép mellett használható a galéria.
  Először a PDF-ben talált modellhelyet használja, ennek hiányában a törzsbeli
  katalógusoldalt és a munkamenet oldaleltolását. A 120 DPI-s privát oldalképek
  a fotóelőnézet készítésekor, a háttérben keletkeznek, a futás tárhelykorlátjával.
  Nem kell előbb a 3. műveletet közzétenni. Korábbi futáshoz új 1. fotóelőnézetet
  kell indítani; a korábbi elfogadott párosításokat nem módosítjuk automatikusan.
  Takarítás után ezek az előnézetek sem használhatók, a közzétett képek megmaradnak.
- Ismeretlen fájlnévnél a katalógusban szereplő képek megjelenése, a közeli
  modellkódok és színnevek alapján ajánl párosítást. A 0–100 érték heurisztikus
  hasonlóság, **nem valószínűség vagy bizonyított egyezés**.
- A PDF-ből kinyert kép színét csak közvetlenül **a kép alatti**, vízszintesen
  hozzá igazodó, önálló színfeliratból választjuk. Felső, oldalsó vagy a képen
  belüli szöveg nem ad színt, a `COLORS: …` termékleírás sem. Legfeljebb 36
  PDF-pontnyi függőleges távolságot vizsgálunk, a legközelebbi feliratsorban.
  Több eltérő szín esetén bizonytalan marad a PDF-kép színe, nem választunk
  önkényesen. A képfájlnévből biztosan felismert modell/szín továbbra is elsődleges.
  A felirat helyét és a döntést a képi jelölt bizonyítékai is tárolják.
  Ez a beágyazott raszterképekre vonatkozik; a PDF vektoros termékrajzai nem
  válnak ettől önálló képi jelöltté. Új fotóelőnézet szükséges, régi futás nem változik.
- Gyenge (85 alatti), „Nincs biztos találat” státuszú képi találat is kijelölhető
  és tömegesen elfogadható, ha van modell- és színjavaslata. A megerősítő ablak
  megmutatja a bizonytalan fotók számát, és figyelmeztet az ellenőrzésre.
  A „Minden szűrt javaslat kijelölése” ezeket is kijelöli, a lapozástól függetlenül.
  Modell/szín nélküli fotó nem alkalmazható: előbb a „Javaslat javítása” ablakban
  kell megadni a párosítást. A gyenge találat elfogadása felhasználóval,
  időponttal és eredeti pontszámmal naplózódik, az eredeti felismerés megmarad.
- Több nézet, hasonló fazon, apró színeltérés, összetett elrendezés vagy a PDF-ben
  nem szereplő fotó téves javaslatot is eredményezhet. Ellenőrzés kötelező.
- Bélyegképek és a legközelebbi képi jelöltek láthatók. Kézzel módosítható a
  modell, szín és képsorszám. 0 = elsődleges, 1, 2… = további fotók.
  Modellváltáskor a korábbi színválasztás kiürül, akkor is, ha a két modellnek
  azonos nevű színe van. Válassza ki újra az új modell színét. Hiányzó,
  megszűnt vagy másik modellhez tartozó színnél a javítóablak mezőhibát mutat,
  nem általános oldalbetöltési hibát. A hibás javaslat nem mentődik el.
- Fájlnév: kötőjelek/szóközök nélküli nagybetűs modellkód, `_`, ASCII-ra
  alakított nagybetűs színnév, opcionális `_1` utótag, `.jpg`.
- JPEG-re kódolás: EXIF-tájolás alkalmazása, átlátszóság fehérre alakítása.
  Az eredeti nem változik. Azonos célnevek ütközése blokkolja az alkalmazást.
- Jóváhagyás után új verziózott fotócsomag készül; ZIP-ben letölthető.
  **A `color_images` tábla ekkor még nem változik.** A 4. művelet kapcsolja be.

### 2. Katalógusoldal, csoport, sorrend és exkluzivitás

- A fotó területére eső modellkódokat háttérvizsgálattal különbözteti meg a
  termékadatként szereplő feliratoktól. Nem fehér háttérhez kötjük: a szürke vagy
  más egyszínű, üres háttér is elfogadható. A betűk saját vonásait nem használjuk
  a háttér változatosságának méréséhez. Csak erős képátfedés és több irányban
  változatos fotóháttér együtt eredményez automatikus kihagyást.
- A biztosan képre írt feliratok kimaradnak az oldalszám, sorrend, ismétlődésvizsgálat
  és a képi párosítás modellhorgonyai közül. Nem fogyasztanak sorrendi sorszámot.
  Ha egy terméknek csak ilyen előfordulása van, hiányzó találatként marad meg,
  nem kap a fotó alapján hibás oldalszámot. A terméktörzs modellkódja/neve nem változik.
- A részleges átfedést, nem egyértelmű hátteret és sikertelen háttérelemzést nem
  szűrjük ki észrevétlenül. A találat megmarad, és az erre épülő metaadat-javaslat
  ellenőrizendő. Ez heurisztikus vizsgálat, nem minden PDF-elrendezésben tévedhetetlen.
- A **Képre írt és bizonytalan modellfeliratok** külön, lapozható ellenőrzőlista
  megőrzi a modellt, nevét, fizikai PDF-oldalát és a döntés indokát. A PDF-oldal
  a forrás meglétéig megnyitható. E lista sorai nem jelölhetők ki és nem alkalmazhatók
  törzsadat-módosításként. Ugyanez a szűrés és napló a 0., 1. és 2. műveletnél érvényes.
  Már meglévő futás nem változik automatikusan: új előnézetet kell indítani.
  A vizsgálat oldalanként egy, legfeljebb kétmillió pixeles ideiglenes renderképet
  használ, nem készít külön publikált képcsomagot, nem igényel új Python-csomagot.
- A modellkód szóköz/kötőjel/alsóvonás eltérésekkel is kereshető; a kódrészlet
  nem egyezhet más hosszabb kód közepén.
- Sorrendjavaslat: PDF-oldalanként vizuális sorok, fentről lefelé, balról jobbra.
  A `catalog_sort` globális sorrendjavaslat 10, 20, 30… lépésekben, hogy legyen hely
  kézi beszúráshoz; a többször előforduló modell csak egy helyet foglal a sorrendben.
  A `catalog_group_sort` a tartalomjegyzékben felismert csoportok sorrendje,
  szintén 10, 20, 30… értékekkel. Már elkészült futások javaslatai nem íródnak
  át automatikusan; a bővített felismeréshez új előnézet szükséges.
- A nyomtatott oldalszámot az oldal alján található szám alapján ismeri fel.
  Ez nem a fizikai PDF-oldalszám. Ha nem olvasható egyértelműen, a beállított
  oldaleltolásból számított oldalszám csak ellenőrizendő javaslat.
  Ha a felismerhető lábléc és a katalógus oldaleltolása ütközik, az alkalmazás
  blokkolt: rendezze az oldaleltolást a Katalógusok törzsben, majd válassza az
  **Újraszámítás a jelenlegi oldaleltolással** gombot a feldolgozási műveletek alatt.
  A megerősítésben a régi és jelenlegi eltolás is látszik. Új, fotók nélküli
  munkamenet és háttérben készülő metaadat-előnézet indul; az oldal automatikusan
  erre vált. Várja meg az **Előnézet kész** állapotot, majd ellenőrizze és alkalmazza
  a kijelölt javaslatokat. A PDF-et és a fotókat nem kell ismét feltölteni.
  A szerveren a PDF-ről külön magánmásolat készül (fotómásolat nem), ezért a régi
  munkamenet forrásainak későbbi takarítása nem teszi tönkre az új futást.
  A régi futás, javaslatok és fotópárosítások nem változnak. A forrásmunkamenet
  azonosítója és eredeti eltolása bekerül az új futás beállításaiba.
  Hiányzó/módosult forrás-PDF, folyamatban lévő feldolgozás vagy megváltozott
  szezon/márka/rendelőlaptípus esetén az újraszámítás nem indítható.
  A program nem változtatja meg automatikusan az oldaleltolást.
  Az „Oldal eltérés” értéke = fizikai PDF-oldalszám − nyomtatott oldalszám;
  például a PDF 10. lapján nyomtatott 8 esetén **2**. Ellenőrizze több oldalon.
  Ha a régi munkamenetben van még elfogadandó fotópárosítás, azt az eltolás
  módosítása előtt fejezze be. A már elfogadott fotócsomagok továbbra is használhatók.
- A csoportot a szöveges tartalomjegyzék nyomtatott kezdőoldalai alapján ajánlja,
  a következő kezdőoldal előttig. **A hibás tartalomjegyzéket nem értelmezi át
  PDF-oldalszámként és nem javítja automatikus eltolással.** Az előnézetben látszik
  a felismert tartalomjegyzék, a forrás PDF-oldala és a csoport kezdőoldala.
  Hibás forrásnál a csoport és sorrend a javaslat javítóablakában módosítható.
- Csoportnév: MEN → `MEN'S …`, WOMEN → `WOMEN'S …`; JUNIOR/JUNIORS és
  ACCESSORIES esetén nincs főcsoport-előtag. SHOES/MEN → `MEN'S SHOES`,
  SHOES/WOMEN → `WOMEN'S SHOES`. INDEX és SIZE CHARTS nem termékcsoport:
  ezek kezdőoldala lezárja az előző csoport tartományát. Hiányzó/ütköző csoport
  nem törli a termék meglévő besorolását, hanem ellenőrizendő javaslatot ad.
- A modell melletti ACTIVE/CASUAL feliratot a PDF szövegének geometriai helye
  alapján párosítja: ACTIVE → `Normál AH`, CASUAL → `Normál TC`, nincs felirat →
  üres exkluzivitás. Az ACTIVE WEAR kategórianév nem ilyen jelzés. Kétértelmű
  párosításnál a meglévő exkluzivitás megmarad, kézi ellenőrzés szükséges.
  Az általános terméktörzs szabad szöveges exkluzivitásmezője továbbra is megmarad.
- A meglévő és javasolt érték külön látszik; több PDF-oldalon előforduló modell
  és hiányzó modell külön állapotot kap. A hiányzó modell nem törlődik.
- Mind az öt mező (oldal, terméksorrend, csoport, csoportsorrend, exkluzivitás)
  kézzel javítható, az alkalmazás és visszavonás mindet naplózza és védi a közben
  történt módosítástól. A régi, csak kétmezős előnézetek továbbra is csak a korábban
  rögzített mezőket módosítják. PDF-en kívülre mutató oldalszám nem menthető.
- Új PDF-verzió új munkamenetben feltölthető. Nem kell hozzá újra fotókat feltölteni,
  párosítani vagy átnevezni. A korábbi fotópárosítások megmaradnak.
- Ha a PDF képként mentett oldalakat tartalmaz (attól még, hogy nem szkennelt),
  a modellkódok és jelölések nem olvashatók. Nulla modellkód-találat nem jelent
  sikeres hibamentességi ellenőrzést; ehhez szöveget megőrző PDF szükséges.
  A program nem használ OCR-t és nem küldi külső szolgáltatásba a dokumentumot.

### 3. Oldalankénti JPG

- Választható 150/200/300 DPI; `page-001.jpg`, `page-002.jpg` stb.
- Minden oldal megnyitható ellenőrzéshez. Az új PDF és JPG-k csak megerősítés
  után, új `catalog-pages/generated-catalog-{id}-run-{id}` verzióban lesznek használatban.
- A régi PDF és oldalképek nem íródnak felül. Visszavonáskor a korábbi
  katalógushivatkozások állnak vissza, ha közben nem módosították őket.

### 4. Képhivatkozások

- A kiválasztott katalógus hatókörének meglévő képhivatkozásait ellenőrzi.
- Az elfogadott fotócsomagok legutóbbi modell/szín/képsorszám párosításából
  javasolja a `color_images` létrehozását vagy URL-frissítését. Képsorrend: 1,2,3…
  (a fotó 0-alapú képsorszáma + 1). A képek sorrendje nem tízes lépésű;
  csak a katalógusbeli terméksorrend használ 10,20,30… értékeket. A régi, 1-es
  sorrendű elsődleges képet az új, 1-es sorrendű javaslat cseréli. A már korábban
  létrehozott futások és képsorok nem számozódnak át és nem törlődnek automatikusan;
  az új sorrendhez új fotóhivatkozás-előnézet szükséges.
- Duplikált képsorrend esetén nincs automatikus felülírás. Párosítás nélküli
  régi URL csak diagnosztikai sor, nem kerül automatikusan törlésre.
- A helyi fájl valódi, olvasható képfájl kell legyen. Külső URL-nél csak a
  `CATALOG_IMAGE_HOSTS` listában engedélyezett HTTPS domaineket ellenőrzi,
  nyilvános IP-re rögzített kapcsolattal, átirányítás nélkül. Nem engedélyezett
  külső URL „nem ellenőrzött”, nem automatikusan „hibás”.

## Jogosultság és adatvédelem

Migráció hozza létre a két egyéni jogosultságot (a Szerepkörök alatt):

- `Process:Catalog`: oldal, feltöltés, előnézet, javaslat javítása, privát fájlok.
- `Apply:Catalog`: kijelölt változások alkalmazása és visszavonása.

Az alkalmazáshoz ezen felül a megfelelő törzs módosítási jogosultsága is kell:
Product update, Catalog update, ColorImage create/update; visszavonásnál szükség
esetén ColorImage delete. A szuperadmin gate a meglévő szabály szerint működik.
Más szerepkör automatikusan nem kap hozzáférést.

Tárolás: `catalog_processing_batches`, `catalog_processing_runs`,
`catalog_processing_items`. Eredeti feltöltések és feldolgozási előnézetek privát
`storage/app/private/catalog-processing` alatt. A publikus új fotók
`public/product-images/catalog-run-*` alatt; nem kerülnek Gitbe.

Audit: feltöltő, feldolgozó/alkalmazó felhasználó, időpontok, forrás SHA256,
előző/javasolt/alkalmazott értékek, kiválasztott sorok és visszavonó adatai.
Visszavonás csak változatlan aktuális értékeknél; közben végzett kézi módosítást
nem ír felül. Publikus fájlokat nem töröl automatikusan, így a már használt
hivatkozások megmaradnak. Közvetlenül használt fotócsomag csak a hivatkozásfrissítés
visszavonása után vonható vissza. Takarítás külön, ellenőrzött művelet legyen.

## Tárhelytakarítás

- A munkamenetválasztó mellett a **Teljes munkamenet törlése** gomb egyetlen
  megerősítéssel törli az adott munkamenet összes futását, feldolgozási tételét,
  privát munkakönyvtárát és feltöltött forrásait. Nem kell előbb futásonként
  takarítani. Futás nélküli és már korábban kitakarított munkamenet is törölhető.
  A megerősítés a munkamenetet, futás-/tételszámot, fájlokat, MB-ot és pontos
  privát célkönyvtárakat mutatja. A művelet nem törli a terméktörzset,
  képhivatkozásokat vagy bármely közzétett fotót, katalógus-PDF-et, oldalképet.
  Az alkalmazott hozzárendelések megmaradnak, a még csak javasolt párosítások
  és a visszavonáshoz szükséges futási előzmények végleg elvesznek. A törlésről
  csak egy rövid szervernapló-bejegyzés készül, a futásadatok nem maradnak meg.
  Másik munkamenet által használt forráskönyvtár nem törölhető.
  Részleges fájlrendszer- vagy adatbázishibánál a munkamenet újrapróbálhatóan
  megmarad, előnézetei nem alkalmazhatók. Sikeres törlés után eltűnik a listából.
  A későbbi 4. fotóhivatkozás-vizsgálat nem hozza vissza egy régebbi futás képét
  a törölt, újabb munkamenetben elfogadott és a törzsben megtartott kép helyére.

- A kiválasztott, nem futó futásnál a **Futás munkafájljainak törlése** gomb
  megerősítés előtt megmutatja a pontos privát könyvtárat, fájldarabszámot és MB-ot.
- A privát előnézetek és munkafájlok végleg törlődnek. A futás adatbázisbeli naplója,
  javaslatai és korábbi/alkalmazott értékei megmaradnak. Törölt előnézet nem
  szerkeszthető és nem alkalmazható; a megmaradt forrásból új futás indítható.
- A közös PDF és feltöltött eredeti képek külön, a **Feltöltött forrásfájlok törlése**
  művelettel távolíthatók el, miután ugyanennek a munkamenetnek minden futását
  kitakarították. Ezután új feldolgozáshoz új feltöltés kell.
- Várakozó, feldolgozó vagy alkalmazó feladat mellett az adott munkamenetben
  semmilyen takarítás nem végezhető. Útvonal- és szimbolikuslink-ellenőrzés védi
  a többi könyvtárat; a törlést a végrehajtáskor is újra ellenőrizzük.
- Kizárólag `Apply:Catalog` jogosultsággal érhető el. Nincs automatikus törlés.
- **A publikus fotók, PDF-ek és katalógusoldalak nem törlődnek**, még akkor sem,
  ha pillanatnyilag nincsenek kiválasztva: visszavonás és régi hivatkozások is
  használhatják őket. Ez a funkció a feldolgozási munkaterületet takarítja,
  nem általános nyilvánosfájl-törlő.

Nem változik: ár, rendelés, termék/szín aktív állapota, partnerláthatóság,
terméknevek és katalóguscsoportok.

## Telepítési előfeltételek – nem sima kód-pull

Az első, 2026.11.30-i telepítés előtti előellenőrzés: NAS app Python 3.13.5, `venv` van, `pip` /
`ensurepip`, Pillow és PDFium nincs. Teszttárhelyen az alapértelmezett Python
3.6.8 nem használható, de `/opt/alt/python311/bin/python3.11` elérhető.
A NAS SSH-felhasználónak nincs Docker-socket írási joga, és az általános
`sudo docker` jelszót igényel; az engedélyezett `preorder-admin artisan`
belépési pont nem hozhat létre új host oldali konténert. Nincs meglévő,
olvasható `preorder ... schedule:run` host cron-bejegyzés. Ezért az első
NAS worker konténer indítása egyszeri rendszergazdai feladat.
A javasolt `preorder-v2-dev-catalog-worker` az app aktuális image-ét, a projekt
ismert bind mountját és privát Docker-hálózatát használja, `www-data` userrel.
Az első indításkor a `storage/app/private/catalog-runtime/worker-ready` jelzőre
várjon: ezt csak a csomagtelepítés, migráció és ellenőrzések után szabad létrehozni.
A funkció első telepítése külön migrációt és **tartós háttérfeldolgozó környezetet**
igényel. A telepítő segédparancs védelmeit emiatt nem szabad megkerülni.
A NAS/teszt előkészítés külön privát venv-be telepítette a PDFium/Pillow csomagokat;
a rendszer Pythonját nem módosította. A jelenlegi használhatóságot a
`catalog:doctor --queue-probe` ellenőrzi, nem a rendszer Pythonjának importlistája.
A jelen dokumentumban leírt további javításokhoz nincs új adatbázis-migráció.

1. Python 3.11+ és külön virtuális környezet. Példa Linuxon, az alkalmazás
   könyvtárából, rendszergazda által engedélyezett helyre:

   ```sh
   python3 -m venv /opt/preorder-catalog-venv
   /opt/preorder-catalog-venv/bin/python -m pip install -r infrastructure/catalog/requirements.txt
   ```

2. `.env`: `CATALOG_PYTHON=/opt/preorder-catalog-venv/bin/python`. Windowsos helyi
   teszthez a megfelelő python.exe abszolút útvonala. Nem a default queue driverre
   támaszkodunk: a `catalog_processing` nevű adatbázisos kapcsolat dedikált.
   Az előkészített NAS/teszt kiadás alapértelmezett venv-je a privát
   `storage/app/private/catalog-runtime/venv`; ehhez nem kell `.env`-módosítás.
3. PHP: meglévő DOM, ZIP, GD, cURL; engedélyezett Symfony Process/proc_open.
   `php artisan migrate --force`, majd `php artisan catalog:doctor`.
4. Dedikált, nem root worker, megfelelő írható privát/publikus adatkönyvtárakkal:

   ```sh
   php artisan queue:work catalog_processing --queue=catalog-processing --timeout=1200 --tries=1 --sleep=3 --max-time=3600
   ```

   Supervisor/systemd vagy konténeres felügyelet indítsa újra. A queue
   `retry_after=1800`, a job timeout 1200, a PDF-alfolyamat timeout 900 másodperc.
   Deploy után `php artisan queue:restart` és a felügyelt worker újraindítása.
   Tárhelyen előbb ellenőrizni kell a Python/folyamatindítás/háttérfuttatás
   engedélyezettségét. Ha nem biztosítható, külön izolált worker szükséges;
   **nem váltunk szinkron HTTP-feldolgozásra**.
5. PHP `upload_max_filesize`, `post_max_size`, webserver body limit és tárhelykeret
   összehangolása. Livewire helyett hagyományos multipart feltöltés, így annak
   alapértelmezett 12 MB korlátja nem akadály, a szerver limitek továbbra is élnek.
6. Alapkorlátok: 400 PDF-oldal, 2000 fotó, képenként 40 Mpx, 256 MB feltöltési
   fájl, összesen 1 GB kibontott kép, futásonként 512 MB kimenet, 128 MB szabad
   hely-tartalék. Az eredetik, előnézetek és publikus változatok külön helyet
   foglalnak; a több GB-os csomagokat kis tárhelyen nem szabad engedélyezni.
   A Python alfolyamat Unix alatt 2 GB címtér- és 900 s CPU-korlátot is kap.

## Ellenőrzés

```sh
php -d extension=pdo_sqlite -d extension=sqlite3 infrastructure/scripts/test-worktree.php --filter 'CatalogProcessingTest|DatabaseMigrationTest'
python -m unittest discover -s tests/catalog -v
```

A Python tesztekhez a fixture PDF előállításához ReportLab szükséges; a futó
alkalmazásnak nem. A rendszer nem használ teszt/éles adatbázisból származó adatot
a Python tesztekben. Helyi valódi mintán is ellenőrzendő a kiolvasás és renderelés.

Hivatalos API-háttér:
[PDFium renderelés és objektumok](https://pypdfium2.readthedocs.io/en/stable/python_api.html),
[Laravel queue worker és időkorlátok](https://laravel.com/docs/12.x/queues).
