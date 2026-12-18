# Rendelések beküldése ERP API-n

## Jogosultság és beállítás

A rendelésválasztó **Kijelölt rendelések beküldése az ERP API-ra** gombját aktív,
területi képviselő szerepű partnerfelhasználó használhatja, akinek az e-mail-címe
az admin `users` táblában is megtalálható (kis-/nagybetűtől független egyezés).
A szerver minden előkészítésnél és minden egyedi küldésnél újra ellenőrzi ezt,
valamint a kijelölt rendelések elérhetőségét és a kiválasztott szezont.

Admin: **Rendszerbeállítások → ERP rendelés API**.

- Megtekintési jogosultság: `View:ErpOrderApiSettings`.
- Módosítási jogosultság: `Update:ErpOrderApiSettings`.
- Környezetenként külön engedélyező kapcsoló, HTTPS URL és teljes Authorization
  fejlécérték állítható be (például `Bearer …`, az `Authorization:` mezőnév nélkül).
- A fejlécértéket az alkalmazás kulcsával titkosítva tároljuk; a korábbi értéket
  nem tesszük az oldal HTML-jébe vagy Livewire-állapotába. Üresen hagyva megmarad.
- Csak megbízható ERP-végpontot szabad megadni. A POST-ot az alkalmazásszerver
  küldi, TLS-ellenőrzéssel, átirányítás és automatikus újrapróbálás nélkül.
  Kapcsolódási időkorlát: 5 másodperc; teljes kérés: **300 másodperc rendelésenként**.
  A folyamatban lévő küldés 360 másodpercig védett az ismételt beküldéstől
  (300 másodperc kérés + 60 másodperc biztonsági idő a válasz mentésére).
  Ezután is csak új, külön megerősített küldés indítható; automatikus újrapróbálás nincs.
- A beállítás mentése nem indít próbaküldést. Titkot ne küldjünk chatben.

A PHP/FPM és a webszerver/proxy kéréskorlátja is engedjen legalább 300 másodpercet,
a kérés előkészítéséhez és az eredmény mentéséhez szükséges ráhagyással
(például 360 másodperces vagy hosszabb teljes kerettel). A pontosan 300 másodperces
külső korlát nem hagy időt az előkészítésre és a kapott ERP-válasz mentésére.
Ezeket a `Http::timeout()` nem módosítja. A verziózott NAS Nginx-konfigurációban
nincs külön `fastcgi_read_timeout`, ezért a hosszabb várakozás bevezetésekor ezt
a runtime-beállítást is ellenőrizni/egyeztetni kell. Az alkalmazáskód módosítása
önmagában nem változtat tárhely- vagy konténerkonfigurációt.

### Ideiglenes ERP tanúsítványkivételek

2026-12-10-i kifejezett kérésre **csak `staging` környezetben**, kizárólag a
`https://194.149.43.250/api/Order/create` végpontnál (az explicit `:443` porttal
megadott változatánál is) kikapcsolt a TLS-tanúsítvány ellenőrzése.

2026-12-15-i kifejezett kérésre **`staging` és `production` környezetben is**
kivételt kapott a következő két pontos URL:

- `https://194.149.43.250:19620/api/OrderExt/createext`
- `https://cloud7.erp2u.hu:19620/api/Order/createext`

A két cím eltérő útvonalát szándékosan pontosan így ellenőrizzük. A kivétel nem
vonatkozik más portra, útvonalra, query paraméteres vagy hasonló nevű címre.
A kapcsolat
továbbra is HTTPS, de a szerver hitelességét és a tanúsítvány névegyezését nem
ellenőrzi; ez közbeékelődéses támadás kockázatával jár. Minden ilyen küldéshez
figyelmeztetés kerül az alkalmazásnaplóba, hitelesítési adat nélkül.

Éles környezetben csak a két új, 19620-as cím kivétel; a korábbi 443-as címeknél
megmarad az ellenőrzés. A NAS-on és bármely más URL-nél az ellenőrzés bekapcsolva marad.
Az átirányítás továbbra is tiltott, automatikus újrapróbálás nincs. Megfelelő
tanúsítvány és API-domain beállítása után ezt az ideiglenes kódkivételt el kell
távolítani. A telepítés önmagában nem küld be és nem küld újra rendelést.

## Használat

Egyszerre legfeljebb 1000, az aktuális szezonban elérhető rendelés jelölhető ki.
A felugró ablakban egy közös, legfeljebb 250 karakteres megjegyzés adható meg.
Indítás előtt minden kijelölt rendelés adatait és árait ellenőrizzük; hibás
rendelés esetén még egyetlen POST sem indul el.

Indítás után rendelésenként egy POST készül, egymás után. A felületet nyitva kell
hagyni a befejezésig. Bezárás/frissítés esetén a már elindított kérés még
befejeződhet, a hátralévő rendelések viszont nem kerülnek automatikusan sorra.
Igazolt siker esetén a kapott ERP-azonosítót az `orders.sordid` mezőbe mentjük,
és a rendelés státusza **Betöltve** (`loaded`) lesz. E-mailt nem küldünk.
A betöltött rendelés zárolt: nem szerkeszthető, nem importálható és nem nyitható
vissza piszkozatba. A státuszváltás külön rendelési eseménynaplót kap, a küldési
naplóval és a `sordid` mentésével azonos tranzakcióban. Hibánál vagy bizonytalan
kimenetelnél a korábbi státusz és ERP-azonosító változatlan. Az explicit újraküldés
továbbra is elérhető külön megerősítéssel, de nem nyitja vissza a rendelést.
Korábbi API-küldések státuszát nem módosítjuk visszamenőleg.

A küldés előtt visszaellenőrizzük a jóváhagyott adatcsomag lenyomatát. Ha közben
ár, rendelés, cikkcsere, dátum vagy API-beállítás változott, új előkészítés szükséges.

### Egyedi beküldés a rendelőlapról, ideiglenes céladatokkal

A rendelőlap fejlécében is megjelenik a **Rendelés beküldése az ERP API-ra** gomb,
ugyanazzal az aktív területi képviselő + adminfelhasználói e-mail-egyezés
ellenőrzéssel. Megosztott rendelőlapon nem érhető el. A felugró ablak kizárólag
a megnyitott rendeléshez kötött, más rendelésazonosítóval nem használható.

A partnerkód, címkód és rendeléstípus az eredeti értékekkel indul, de erre az
egy beküldésre módosítható. A partnerkód `P` betűvel vagy nélküle is megadható;
az ERP pozitív, 32 bites egész azonosítót kap, vezető nullák nélkül. Címkódnak
szintén pozitív egész azonosító kell. Rendeléstípusként aktív törzsbeli kód
választható; az adminisztratív felülírást nem korlátozza az eredeti cím típuslistája.
A partner–cím összetartozását az ERP ellenőrzi, helyi törzsbe nem mentünk új címet.

A céladatok közül csak a `Partnid`, `ShippingAddrid`, `Sorddocid` változhat.
Az eredeti rendelés partner-, cím- és típusmezője, sorai változatlanok maradnak.
A hivatkozás és országkód mindig az eredeti rendelésből származik; az API-ban
küldött árakat és pénznemet az alábbi árforrás-választó szabályozza.
Siker esetén a kapott `sordid` visszaíródik az eredeti rendeléshez, amelynek
státusza Betöltve lesz. A céladatokat a megerősítéskor zárolt beküldési állapot rögzíti;
utólagos kliensoldali átírás nem módosítja az induló csomagot.

A küldési napló partner- és címkódja a ténylegesen beküldött céladatot mutatja;
a három célmező a napló üzenetében és a technikai alkalmazásnaplóban is szerepel,
Authorization nélkül. A választóoldali tömeges beküldés nem kap felülíró mezőket.
Az ismételt küldés, jogosultság-visszaellenőrzés és bizonytalan kimenet kezelése
változatlan; bezárás/újranyitás után ismét az eredeti rendelési értékek jelennek meg.

#### Árforrás kiválasztása a rendelőlapi API-ablakban

Kizárólag a rendelőlapról indított, egyedi beküldésnél választható:

- **Rendelőlap szerinti árak** (alapértelmezett): a rendelés eredeti nagyker/
  disztribútor árlistájának aktuális, publikált árai, a rendelés pénznemével.
  Nem a rendelési sorok korábban elmentett `unit_price` értékei. A rendelőlap
  is az aktuális árlistából olvas; egy későbbi árlistafrissítés ezért eltérhet
  a sor utolsó mentésekor tárolt egységártól.
- **Árlista**: az aktuális szezonban publikált árakat tartalmazó, aktív nagyker/
  disztribútor listák választhatók aktív pénznemmel. A választó kódot, nevet és
  pénznemet mutat. Mindkét API-ármező a választott lista árából készül, a
  `Cart.Curid` annak pénzneme lesz; átváltás és más árlistára visszaesés nincs.
- **Ár nélkül**: az `OrignalSelPrc` és `SelPrc` mező egyaránt JSON `null`
  (nem üres szöveg és nem nulla), a `Cart.Curid` a rendelés eredeti pénzneme.
  Ilyenkor nem szükséges meglévő vagy pozitív ár, de a cím, ország, pénznem,
  SKU, mennyiség és gyűjtő érvényességi ellenőrzései továbbra is érvényesek.
  A `null` ERP-oldali elfogadását az ERP API szabályozza; nem feltételezünk
  automatikus árképzést.

Cikkcserekor a végleges helyettesítő SKU modelljének ára érvényes a kiválasztott
árlistából. A gyűjtő nem bomlik fel, az egységár a teljes gyűjtő ára. Hiányzó,
nem egyértelmű vagy nem pozitív ár esetén még az első POST előtt megáll a küldés
(az Ár nélkül mód kivételével). Más szezon árát nem használjuk.

A választott módot az indításkor zárolt beküldési állapot rögzíti; a küldés előtt
újraépített ár/pénznem lenyomatának a jóváhagyott adatcsomagéval egyeznie kell.
Közben megváltozott ár, pénznem vagy inaktivált lista esetén új előkészítés kell.
Az árforrás és a kiküldött pénznem a küldési naplóba is bekerül. A rendelés
eredeti árlistája, pénzneme, mentett sorárai és tételei nem íródnak át.
A rendelésválasztóról indított tömeges API-beküldés működése változatlan marad;
ott nincs árforrás-választó. Az Excel ERP-export sem változik.

## JSON-párosítás

Minden rendelés külön objektum, a következő szerkezettel:

```json
{
  "Create": {
    "Sorddocid": "VRELO",
    "OrderNumber": "VEK-005496",
    "OrderDate": "2026-12-08",
    "Note": "Közös megjegyzés",
    "Partnid": 45447,
    "ShippingAddrid": 113717,
    "ShippingId": "GH",
    "PaymentId": "UT",
    "Cart": {
      "Curid": "HUF",
      "CountryId": "HU",
      "Items": [
        {
          "CartId": 1,
          "ItemCode": "T04038W2603.S",
          "Quantity": 4,
          "OrignalSelPrc": 10800,
          "SelPrc": 10800
        }
      ]
    }
  }
}
```

- `Sorddocid`: a rendeléstípus kódja; `OrderNumber`: a változatlan hivatkozási szám.
- `OrderDate`: az aktuális budapesti nap; `Note`: a közös megjegyzés.
- `Partnid`: ERP partnerkód `P` és vezető nullák nélkül, pozitív egész számként.
  Betűs utótagú partnerkódot nem alakítunk át találgatással.
- `ShippingAddrid`: a rendelés címkódja, pozitív egész számként.
- `ShippingId`: mindig `GH`; `PaymentId`: mindig `UT`.
- `Curid`: alapból a rendelés pénzneme, egyedi árlistaválasztásnál a választott
  árlista pénzneme; `CountryId`: mindig a rendelési cím kétbetűs országkódja.
- `CartId`: az összeállított tételek egytől induló sorszáma.
- `ItemCode`, `Quantity`: az ERP Excel-exporttal közös cikkcsere-, törlés-,
  összevonási és rendezési szabályok szerinti SKU és mennyiség.
- `OrignalSelPrc` (az API által megadott írásmóddal) és `SelPrc`: mindkettő
  a választott nagyker/disztribútori árforrás aktuális ára (alapból a rendelés
  árlistája), nem a rendelési sorban korábban mentett ár. Ár nélkül mindkettő
  JSON `null`. Cikkcserekor az új cikk ára érvényes a kiválasztott árlistából.
- A gyűjtő egyben, gyűjtő SKU-ként kerül át. Mennyisége a gyűjtők száma;
  egységára a modell aktuális ára × a gyűjtőben lévő darabok száma.
  Áras küldésnél a hiányzó/nem egyértelmű/nem pozitív ár hibát jelez;
  a hiányzó vagy hibás gyűjtőtartalom Ár nélkül módban is hiba.

## Válasz, ismétlés és napló

Siker kizárólag HTTP **200** és a következő értelmű válasz:

```json
{"sordid": 331330, "success": true}
```

A pozitív egész `sordid` mentésre kerül a rendeléshez és a naplóba. HTTP **400**
esetén az ERP hibaszövegét jelenítjük meg, például
`Duplicate OrderNumber:VEK-005498`. Ilyenkor a korábbi `sordid` megmarad.
Időtúllépés, más HTTP-kód vagy nem igazolt sikeres válasz esetén az eredmény
**bizonytalan**, ellenőrizni kell az ERP-ben. Automatikus újrapróbálás nincs.

Kapcsolati hibánál az adminnapló **Üzenet** oszlopa és a partneroldali eredménylista
a felismerhető okot is kiírja: például **Kapcsolat elutasítva (Connection refused)
(cURL 7)**, időtúllépés, DNS-, tanúsítvány- vagy TLS-hiba. A cURL 7 önmagában
csak sikertelen kapcsolódást jelent; „Connection refused” csak akkor jelenik meg,
ha a hiba kifejezetten ezt jelzi. A technikai alkalmazásnaplóban a kategória és
a rendelkezésre álló cURL-kód is szerepel. Nyers kivételüzenetet, fejlécet vagy
URL-t nem írunk ki, így hitelesítési adat nem kerül a diagnosztikába.
A korábbi naplóbejegyzések utólag nem változnak meg. A javítás önmagában nem
küld újra rendelést, és nem módosítja a bizonytalan kimenetel kezelését.

Korábbi kísérlet vagy ERP-azonosító esetén újraküldés csak külön checkboxos
megerősítéssel lehetséges. Az API a már létező rendelésszámot elutasítja:
ez létrehozás, nem a korábbi ERP-rendelés módosítása. A hivatkozási számot
soha nem írjuk át az elutasítás megkerülésére. A helyi védelem a párhuzamos
kéréseket és ugyanannak a jóváhagyott küldésnek a megismétlését is tiltja.

Az adminoldali napló minden tényleges kísérlethez tárolja a rendelésazonosítókat,
a kezdeményezőt, IP-címet, időpontot, HTTP-kódot, eredményt és ERP-azonosítót.
Az Authorization érték és a teljes kérés nem kerül a naplóba. A napló akkor is
megmarad, ha a rendelést később törlik. A felület egyes küldési hibák mellett
folytatja a többi rendelést, és rendelésenként mutatja az eredményt.

## Telepítés és ellenőrzés

Új migráció: `2026_12_08_100000_create_erp_order_api_tables.php`.
Új táblák: `erp_order_api_settings`, `erp_order_api_attempts`.
A beállítás induláskor minden környezetben **kikapcsolt**. A migráció létrehozza
a két jogosultságot, de nem adja meg automatikusan szerepköröknek.
Az `orders.sordid` a meglévő mező; nem kell újra létrehozni.

Telepítéshez a sémaváltozásokra vonatkozó külön ellenőrzött folyamat és
adatbázismentés szükséges. A NAS/teszt helper konkrét, tartalomhoz kötött
`-PrepareErpOrderApi` kapcsolója csak ezt az egy migrációt engedélyezi;
[telepítési leírás](preorder-deployment.md#erp-rendelés-api-első-telepítése).
A rutin védelmeket nem szabad kikapcsolni. Új függőség vagy frontend-build nem szükséges.

A tesztek kizárólag hamisított HTTP-válaszokat használnak. Valódi ERP-kapcsolatot
nem igazolnak; az adminbeállítás után külön, egyeztetett próbarendeléssel kell
ellenőrizni a tényleges ERP-beküldést.
