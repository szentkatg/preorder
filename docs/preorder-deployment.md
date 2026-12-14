# Állandó NAS- és tesztfrissítés

A szokásos, kódot és előre elkészített publikus fájlokat érintő frissítésekhez
mindig ugyanazt a belépési pontot használjuk, nem kiadásonként új `.tmp` szkriptet.
Az éles rendszer nem választható célpont. A parancs nem készít automatikus commitot.

## Parancsok

A `feature/pricing-module` worktree gyökerében, ellenőrzött és commitolt változásokkal:

```powershell
powershell.exe -NoProfile -File infrastructure/scripts/deploy-preorder.ps1 -Target Both -Mode Deploy -Publish
```

A `-Publish` feltölti ugyanazt a commitot a NAS és a teszt rögzített GitHub-ágára.
Nélküle a már feltöltött ágaknak kell a helyi HEAD-re mutatniuk. `-Target Nas`
vagy `-Target Staging` egyetlen környezetet választ ki.

Telepítés, mentés, maintenance és Git-feltöltés nélküli ellenőrzés:

```powershell
powershell.exe -NoProfile -File infrastructure/scripts/deploy-preorder.ps1 -Target Both -Mode Check
```

A Check a commitolt HEAD-et vizsgálja; a helyi nem commitolt változásokat nem
teszteli a szerveren. Eltérő szerververziónál előkészítési ellenőrzés történik,
azonos verziónál a belépőoldalak működését is ellenőrzi.

## Engedélyezés

A jóváhagyó felületen kizárólag az alábbi konkrét parancselőtaghoz érdemes tartós
engedélyt adni, ha a felület és a szervezeti szabályzat ezt megengedi:

```text
powershell.exe -NoProfile -File infrastructure/scripts/deploy-preorder.ps1
```

A munkakönyvtár mindig ez a worktree legyen. Ne adjunk általános `powershell.exe`,
`ssh`, tetszőleges szkript vagy teljes gépelérés engedélyt. A beállítás nem írja
felül a központi szabályokat; rendkívüli műveletnél további jóváhagyás maradhat.
A szkript módosítása továbbra is kódellenőrzést igényel.

## Biztonsági lépések

- Rögzített gépek, SSH-portok, hostkulcs-ellenőrzés, alkalmazásgyökerek,
  adatbázisok, repository és ágak ellenőrzése; csak fast-forward telepítés.
- Mindkét cél előellenőrzése még az első maintenance előtt.
- Környezetenként maintenance, privát tömörített teljes adatbázismentés és
  visszaolvasásos integritásellenőrzés, aztán telepítés és cache-újraépítés.
- A meglévő nem átmeneti táblák tartalmi lenyomatának, a nézeteknek, a `.env`
  és a könyvtárvédelem változatlanságának ellenőrzése, majd visszakapcsolás.
- NAS-on tényleges Nginx/FPM belépőoldalak; teszten alkalmazásszintű belépőoldalak
  és a publikus könyvtárvédelem 401 válaszának ellenőrzése.
- Telepítés előtt a várakozó/futó katalógusműveletek befejezését megvárjuk:
  a telepítő aktív futás esetén maintenance nélkül leáll. Cache-újraépítés után
  `queue:restart` jelzi a felügyelt workereknek az új kód betöltését. Az utóellenőrzés
  már a jelenlegi protokollverziójú worker visszajelzését kéri, nem elég egy régi
  folyamat sikeres PDF-renderelése. A katalógus-runtime ellenőrzése a későbbi
  normál kódfrissítéseknél is automatikus; ehhez nem kell új migrációs kivétel.

Az adatbázismigráció, függőség-, frontendforrás-, konténer-, CI- vagy
környezetkonfiguráció-változás előtt a parancs megáll. Ezek külön ellenőrzött
előkészítést igényelnek; a script nem futtat önállóan migrációt vagy Composert.
Különleges kiadáshoz sem használunk automatikusan új nevű ideiglenes telepítőt.

### Katalógusfeldolgozás első telepítése

Külön, SHA256-tal rögzített kivétel: `2026_11_30_100000_create_catalog_processing_tables.php`.
Nem általános migráció- vagy shellengedély. Az éles továbbra sem célpont.

```powershell
powershell.exe -NoProfile -File infrastructure/scripts/deploy-preorder.ps1 -Target Both -Mode PrepareCatalog -PrepareCatalogProcessing
powershell.exe -NoProfile -File infrastructure/scripts/deploy-preorder.ps1 -Target Both -Mode Deploy -Publish -PrepareCatalogProcessing
```

Előfeltétel a NAS-on külön létrehozott `www-data` worker-konténer; Synology-n
a NanoCPUs/CFS hiba miatt nem használunk CPU-kvótát (`--cpus=0`). A konténer
kezdetben privát ready-jelzőre vár. A PrepareCatalog nem indít maintenance-et,
nem vált Git-verziót, és nem migrál: külön venv-be telepít pontos csomagverziókat,
privát naplóval, SHA256-ellenőrzött hivatalos pip-wheelből, kizárólag bináris
csomagokkal. Nem módosít rendszer-Pythont, `.env`-et vagy `.htaccess`-t.
A három képkimeneti könyvtár jogosultságát ellenőrzi/előkészíti, és a helyi
`public/.user.ini`-ben 256 MB-os feltöltést állít be. A korábbi INI és könyvtárjogok
privát mentésbe kerülnek. Stagingen a meglévő crontab megtartásával egy izolált,
`flock`-kal védett, percenkénti indítót vesz fel; ez is a ready-jelzőig vár.

A Deploy teljes mentés után csak ezt az egy migrációt futtatja. A meglévő adatok
lenyomata változatlan kell maradjon; csak a három üres katalógusfeldolgozó tábla,
egy migrációs sor és a `Process:Catalog`, `Apply:Catalog` web-jogosultság jelenhet
meg. Nem rendel jogosultságot szerepkörhöz. Ellenőrzés után nyitja meg a workert.
A végső health check valódi queue-próbával, nem-root workerből készített
szintetikus PDF-kiolvasással és JPEG-rendereléssel is ellenőriz. Nem hoz létre
üzleti katalógust/terméket vagy publikált oldalképet. Ugyanazon release Resume
esetén a `-PrepareCatalogProcessing` kapcsoló ismét szükséges.

### Partnerfelhasználók címenkénti kiegészítő hozzáférése

A `-PreparePartnerAddressGrants` kapcsoló kizárólag a SHA256-tal rögzített
`2026_12_14_150000_create_partner_user_address_grants_table.php` migrációt engedi.
Más séma-előkészítési kapcsolóval nem kombinálható; éles környezetet nem céloz.

```powershell
powershell.exe -NoProfile -File infrastructure/scripts/deploy-preorder.ps1 -Target Both -Mode Deploy -Publish -PreparePartnerAddressGrants
```

Maintenance és ellenőrzött teljes mentés után egy üres kapcsolótábla és egy
migrációs sor keletkezik. A meglévő üzleti adatok, jelszavak, rendelési sorok,
jogosultságok és cím-/partnerhozzárendelések teljes tartalmi lenyomata változatlan
kell maradjon. A telepítés nem hoz létre felhasználót, és nem csatol címet:
ez később külön jóváhagyott partnerpool-átvételi művelet. A health check a
táblát és a kiegészített hozzáférési lekérdezéseket is ellenőrzi. Resume
esetén ugyanaz a konkrét kapcsoló szükséges.

### Rendelési hivatkozások átállítása

Külön engedélyezett, SHA256-tal rögzített migráció és számozási szolgáltatás:

```powershell
powershell.exe -NoProfile -File infrastructure/scripts/deploy-preorder.ps1 -Target Both -Mode Deploy -Publish -PrepareOrderReferenceNumbers
```

Más séma-előkészítési kapcsolóval nem kombinálható. Mentés és maintenance után
csak az előre eltárolt terv szerinti hivatkozáscseréket engedi az orders táblában;
minden más rendelési mező és üzleti tábla teljes tartalmi lenyomata változatlan
kell maradjon. A két új tábla sorait pontosan a tervhez hasonlítja, és ellenőrzi
a VARCHAR(12) mezőt. Új jogosultság nem keletkezhet. A terv elkészítése kapacitás-
és partnerkód-ellenőrzéssel történik; folyamatban lévő ERP-küldésnél megáll.
A régi–új megfeleltetés a privát release-mentésben és az adatbázisban is megmarad.
Resume esetén ugyanaz a konkrét kapcsoló szükséges. Az éles továbbra sem célpont.

### ERP rendelés API első telepítése

A `-PrepareErpOrderApi` kivétel kizárólag a SHA256-tal rögzített
`2026_12_08_100000_create_erp_order_api_tables.php` fájlt engedi át.
Más migráció-előkészítési kapcsolóval nem kombinálható. Nem általános
migrációengedély, és éles környezetet nem céloz.

```powershell
powershell.exe -NoProfile -File infrastructure/scripts/deploy-preorder.ps1 -Target Both -Mode Deploy -Publish -PrepareErpOrderApi
```

Maintenance és ellenőrzött teljes mentés után csak ez az egy migráció fut.
Az összes meglévő üzleti tábla és jogosultság-hozzárendelés változatlan marad;
kizárólag két új web-jog (`View:ErpOrderApiSettings`, `Update:ErpOrderApiSettings`),
egy migrációs sor, az üres `erp_order_api_attempts` tábla és az
`erp_order_api_settings` tábla egyetlen, kikapcsolt, URL/titok nélküli kezdősora
jelenhet meg. A health check ellenőrzi a sémát, jogosultságokat és az API
kapcsolóját, de nem küld HTTP-kérést az ERP-nek. A Resume ugyanazt a konkrét
kapcsolót igényli. Beállítás és külön egyeztetett próbaküldés az adminfelületen
követheti a telepítést; titkot nem adunk meg a telepítési parancsban.

### Névvel mentett oszlopnézetek első telepítése

A külön ellenőrzött `2026_12_03_100000_create_admin_column_presets_table.php`
migráció csak az üres `admin_column_presets` táblát hozza létre. A kapcsoló
kizárólag ezt a SHA256-tal rögzített fájlt engedi át, nem általános migrációengedély.
Másik migráció-előkészítési kapcsolóval nem kombinálható.

```powershell
powershell.exe -NoProfile -File infrastructure/scripts/deploy-preorder.ps1 -Target Both -Mode Deploy -Publish -PrepareAdminColumnPresets
```

Maintenance és ellenőrzött teljes mentés után csak ezt az egy migrációt futtatja.
A meglévő táblák adatai változatlanok kell maradjanak; csak egy új migrációs sor
és az üres oszlopnézet-tábla jelenhet meg, új jogosultság vagy hozzárendelés nem.
Az utóellenőrzés és a Resume ugyanezt a konkrét kapcsolót igényli.

### Ellenőrzött rendelési napló migrációja

A 2026.11.26-i kiadás külön előkészített kivétel, nem általános migrációengedély:

```powershell
powershell.exe -NoProfile -File infrastructure/scripts/deploy-preorder.ps1 -Target Both -Mode Deploy -Publish -PrepareOrderStatusAudit
```

Ez a kapcsoló kizárólag a `2026_11_26_090000_create_order_status_logs_table.php`
nevű, SHA-256 lenyomattal rögzített migrációt engedi át. Más migráció vagy a
jóváhagyott fájl megváltoztatása továbbra is megállítja a kiadást. A mentés után,
maintenance alatt csak ezzel a konkrét `--path` értékkel fut a migráció. A meglévő
adatok teljes lenyomata változatlan kell maradjon; csak egy új migrációs sor,
egy `View:OrderStatusHistory` / `web` jogosultság és az üres `order_status_logs`
tábla jelenhet meg. Nem módosít szerepkör-hozzárendeléseket. A Resume ugyanehhez
a kiadáshoz szintén igényli a `-PrepareOrderStatusAudit` kapcsolót.

A mentés helyét és az egyedi RunId-t a futás kiírja. A naplók és mentések
privátak: NAS-on `storage/app/private/release-audit`, teszten a release-mappák
melletti `.release-audit` könyvtárban. Nincs automatikus adatbázis-visszaállítás.

Ha a telepítés befejeződött, de az utóellenőrzés/visszakapcsolás szakadt meg,
ugyanazon helyi commit mellett, csak az érintett célra:

```powershell
powershell.exe -NoProfile -File infrastructure/scripts/deploy-preorder.ps1 -Target Staging -Mode Resume -RunId AZ_EREDETI_RUNID
```

A Resume kizárólag az adott RunId-hoz tartozó, már telepített commit ellenőrzését
és visszakapcsolását ismétli. Félbeszakadt telepítést vagy visszaállítást nem
talál ki önállóan. A siker feltétele a végső `PREORDER ... OK` eredmény.
