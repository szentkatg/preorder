# Ellenőrzött éles frissítés

Az éles frissítés külön felhasználói jóváhagyást és külön belépési pontot igényel.
A NAS/teszt telepítő jogosultsága nem terjed ki rá.

```powershell
powershell.exe -NoProfile -File infrastructure/scripts/deploy-production.ps1 -Mode Check -Commit A_TESZTEN_MAR_FUTO_40_KARAKTERES_COMMIT
powershell.exe -NoProfile -File infrastructure/scripts/deploy-production.ps1 -Mode Deploy -Commit A_TESZTEN_MAR_FUTO_40_KARAKTERES_COMMIT
```

A célcommitnak helyben ismertnek és a teszten már telepítettnek kell lennie.
A parancs kizárólag a rögzített éles mappát, adatbázist, SSH-kapcsolatot és
`release/production-20261122` ágat használja. Nem importál tesztadatbázist.
Nem módosít környezeti beállítást, könyvtárvédelmet vagy függőségeket.

A jelenleg felülvizsgált migrációk név szerint engedélyezettek: termék
partneroldali láthatóság, exkluzivitás, főcsoportkód-minta. A láthatósági migráció
a már meglévő termékek új mezőjét igazra állítja; más meglévő oszlop nem változik.
Új migrációkhoz a telepítési szabály külön kódellenőrzése szükséges.

## PR-hivatkozások és címenkénti kiegészítő hozzáférések

Két külön, fájlnévvel és SHA256-tal rögzített kapcsoló, amelyek egymással
kombinálhatók, más séma-előkészítéssel nem:

```powershell
powershell.exe -NoProfile -File infrastructure/scripts/deploy-production.ps1 -Mode Check -Commit A_TESZTEN_FUTO_COMMIT -PrepareOrderReferenceNumbers -PreparePartnerAddressGrants
powershell.exe -NoProfile -File infrastructure/scripts/deploy-production.ps1 -Mode Deploy -Commit A_TESZTEN_FUTO_COMMIT -PrepareOrderReferenceNumbers -PreparePartnerAddressGrants
```

Kizárólag a `2026_12_14_100000_limit_order_references_and_assign_partner_numbers`
és `2026_12_14_150000_create_partner_user_address_grants_table` migrációk
engedélyezettek. A hivatkozásszámozó szolgáltatás tartalma is SHA256-tal rögzített.
A Check csak olvasással ellenőrzi a partnerkódokat, a sorszámkapacitást és a
folyamatban lévő ERP-küldések hiányát; kiírja a tervezett hivatkozáscserék számát.

Maintenance alatt a telepítő újra elkészíti és privát mentésbe rögzíti a pontos
régi–új tervet. A migráció csak e terv szerinti `orders.reference_number`
változtatásokat végezheti el. Az összes többi rendelési mező, rendelési tétel,
felhasználó, jelszó, jogosultság és meglévő üzleti tábla teljes tartalmi lenyomata
változatlan kell maradjon. A számláló- és megfeleltetéstáblát a tervhez hasonlítja,
a hivatkozásmező `VARCHAR(12)` típusát ellenőrzi. Az ERP-küldési napló régi
hivatkozásai nem íródnak át; korábbi ERP-rendelést nem módosít és nem küld újra.

A címenkénti hozzáférési tábla üresen készül el. Nincs automatikus fióklétrehozás
vagy címcsatolás, új jogosultság vagy szerepkör-hozzárendelés. A belső HTTP-próba
a partnerpool és partnerfelhasználók adminoldalát, valamint mindhárom partneroldali
szerepkör rendeléseit is ellenőrzi, megmaradó adatírás nélkül. Megszakítás utáni
Resume ugyanazokat a konkrét kapcsolókat igényli; részleges MySQL DDL-hiba után
előbb külön diagnózis szükséges, nem vak újrafuttatás.

## ERP rendelés API első éles telepítése

Külön, más séma-előkészítéssel nem kombinálható kapcsoló:

```powershell
powershell.exe -NoProfile -File infrastructure/scripts/deploy-production.ps1 -Mode Check -Commit A_TESZTEN_FUTO_COMMIT -PrepareErpOrderApi
powershell.exe -NoProfile -File infrastructure/scripts/deploy-production.ps1 -Mode Deploy -Commit A_TESZTEN_FUTO_COMMIT -PrepareErpOrderApi
```

Csak a `2026_12_08_100000_create_erp_order_api_tables.php` fájl engedélyezett,
a NAS/teszt telepítővel azonos, SHA256-tal rögzített tartalommal. A migráció lehet
az egyetlen függő migráció. A két új tábla (`erp_order_api_settings`,
`erp_order_api_attempts`), a két web-jogosultság és egy migrációs rekord jelenhet
meg; az összes meglévő üzleti adat, jogosultság és hozzárendelés változatlan.
Az üres küldési napló mellett a beállítástábla egyetlen kikapcsolt, URL és titok
nélküli kezdősora megengedett. A teszt hitelesítését vagy beállításait nem másoljuk.
Resume esetén ugyanez a kapcsoló szükséges. A belső HTTP-próba megnyitja az admin
ERP API-oldalt is, de nem küld POST-ot az ERP-nek. Az éles tanúsítványellenőrzés
alapértelmezetten bekapcsolva marad; a korábbi 443-as tesztkivétel élesre nem
terjed ki. A 2026-12-15-én külön jóváhagyott két pontos 19620-as URL kivétele
élesben is érvényes; a címeket és korlátozásokat a `docs/erp-order-api.md` rögzíti.

## Katalógusfeldolgozás és névvel mentett oszlopnézetek első kiadása

Két külön, fájlnévvel és SHA256-tal rögzített kivétel:
`-PrepareCatalogProcessing` és `-PrepareAdminColumnPresets`. Együtt is
használhatók; az auditmigrációval viszont nem kombinálhatók.

```powershell
powershell.exe -NoProfile -File infrastructure/scripts/deploy-production.ps1 -Mode Check -Commit A_TESZTELT_COMMIT -PrepareCatalogProcessing -PrepareAdminColumnPresets
powershell.exe -NoProfile -File infrastructure/scripts/deploy-production.ps1 -Mode PrepareCatalog -Commit A_TESZTELT_COMMIT -PrepareCatalogProcessing -PrepareAdminColumnPresets
powershell.exe -NoProfile -File infrastructure/scripts/deploy-production.ps1 -Mode Deploy -Commit A_TESZTELT_COMMIT -PrepareCatalogProcessing -PrepareAdminColumnPresets
```

A PrepareCatalog maintenance és kód-/adatbázisváltás nélkül külön privát Python
venv-et készít. Csak a teszten már használt `pypdfium2==5.14.0` és `Pillow==13.0.0`
csomagokat másolja át, minden csomagfájlt a RECORD SHA256 értékével ellenőrizve.
Üzleti fájlokat, katalógusokat és termékképeket nem másol; nem módosít rendszer-Pythont,
`.env`-et, `.htaccess`-t vagy feltöltési INI-beállításokat. A korábbi crontabot privát
mentésbe teszi és változatlanul megtartja; egy külön, flock-védett, percenkénti
éles queue-indítót ad hozzá. Az új indító a sikeres adatbázis-ellenőrzésig nem dolgozik.
A NAS/teszt futtatók célpontlistája továbbra sem engedi az éles rendszert.

Mentés után csak a két felülvizsgált migráció futhat: négy üres új tábla, két
katalógusjogosultság és két migrációs sor jelenhet meg. Meglévő adatok,
jogosultságok és hozzárendelések változatlanságát lenyomat ellenőrzi. Az éles
HTTP-próba a partneroldali szerepköröket is végigpróbálja, adatbázis-visszagörgetéssel;
a végső ellenőrzés valódi, nem-root workerrel futtatott szintetikus PDF-próbát végez.
Megszakadás utáni Resume ugyanazokat az előkészítési kapcsolókat igényli.

A rendelési eseménynapló migrációja külön előkészített kivétel. Csak az alábbi
kapcsolóval engedélyezett, és a teszten már futó fájl SHA-256 lenyomatát is
ellenőrizzük (nem elegendő az azonos fájlnév):

```powershell
powershell.exe -NoProfile -File infrastructure/scripts/deploy-production.ps1 -Mode Check -Commit A_TESZTELT_COMMIT -PrepareOrderStatusAudit
powershell.exe -NoProfile -File infrastructure/scripts/deploy-production.ps1 -Mode Deploy -Commit A_TESZTELT_COMMIT -PrepareOrderStatusAudit
```

Ekkor a `2026_11_26_090000_create_order_status_logs_table` lehet az egyetlen
függő migráció. Az új, kezdetben üres naplótábla mellett kizárólag egy új
`View:OrderStatusHistory` / `web` jogosultság és egy migrációs sor kerülhet be.
A meglévő jogosultságok és migrációs rekordok teljes lenyomatát külön is
ellenőrizzük; szerepkör-hozzárendelést nem módosítunk. A belső HTTP-próba a
naplóoldalt és a visszanyitó gomb fejlécbeli helyét is ellenőrzi. Megszakadás
után a Resume-hoz is szükséges a `-PrepareOrderStatusAudit` kapcsoló.

Menet: előellenőrzés, Git-publikálás, kód- és konfigurációmentés, maintenance,
teljes ellenőrzött adatbázismentés, fast-forward kódfrissítés, a megengedett
migrációk futtatása, cache-újraépítés, belső HTTP-próba, meglévő üzleti adatok
változatlanságának ellenőrzése és visszakapcsolás. A HTTP-próba csak a saját
CLI-folyamatában kerüli meg a maintenance módot, nyilvánosan nem.

A privát mentések a `/home/szeganet/.preorder-production-releases` könyvtárban
vannak, a futás kiírja a RunId-t és a mentési helyet. A kódarchívum mellett a
`.env`, a `.htaccess` és a teljes tömörített adatbázismentés is megmarad.

Hibánál nincs automatikus adatbázis-visszaállítás. Diagnózis után ugyanazzal a
célcommittal és az eredeti RunId-val a `-Mode Resume -RunId ...` ismétli az
idempotens telepítési lépéseket és az ellenőrzéseket. A megállás utáni maintenance
nem oldható fel vakon; előbb a kód/séma és az üzleti adatok ellenőrzése szükséges.

A siker feltétele a `PRODUCTION DEPLOY OK`, amely előtt a telepítő a publikus
HTTPS-belépőoldalakat is ellenőrzi. A helyi HEAD tartalmazhat új telepítési segédprogramokat is;
ezért a `-Commit` a teszten már futó alkalmazásverzióra mutasson, ne automatikusan
az új segédprogram commitjára.
