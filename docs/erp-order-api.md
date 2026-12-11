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
  Kapcsolódási időkorlát: 5 másodperc; teljes kérés: 30 másodperc.
- A beállítás mentése nem indít próbaküldést. Titkot ne küldjünk chatben.

### Ideiglenes teszt-ERP tanúsítványkivétel

2026-12-10-i kifejezett kérésre **csak `staging` környezetben**, kizárólag a
`https://194.149.43.250/api/Order/create` végpontnál (az explicit `:443` porttal
megadott változatánál is) kikapcsolt a TLS-tanúsítvány ellenőrzése. A kapcsolat
továbbra is HTTPS, de a szerver hitelességét és a tanúsítvány névegyezését nem
ellenőrzi; ez közbeékelődéses támadás kockázatával jár. Minden ilyen küldéshez
figyelmeztetés kerül az alkalmazásnaplóba, hitelesítési adat nélkül.

Éles környezetben, a NAS-on és bármely más URL-nél az ellenőrzés bekapcsolva marad.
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

Csak a `Partnid`, `ShippingAddrid`, `Sorddocid` változhat. Az eredeti rendelés
partner-, cím- és típusmezője, sorai változatlanok maradnak. A hivatkozás,
pénznem, országkód, árlista és aktuális árak az eredeti rendelésből származnak.
Siker esetén a kapott `sordid` visszaíródik az eredeti rendeléshez, amelynek
státusza Betöltve lesz. A céladatokat a megerősítéskor zárolt beküldési állapot rögzíti;
utólagos kliensoldali átírás nem módosítja az induló csomagot.

A küldési napló partner- és címkódja a ténylegesen beküldött céladatot mutatja;
a három célmező a napló üzenetében és a technikai alkalmazásnaplóban is szerepel,
Authorization nélkül. A választóoldali tömeges beküldés nem kap felülíró mezőket.
Az ismételt küldés, jogosultság-visszaellenőrzés és bizonytalan kimenet kezelése
változatlan; bezárás/újranyitás után ismét az eredeti rendelési értékek jelennek meg.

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
- `Curid`: a rendelés pénzneme; `CountryId`: a rendelési cím kétbetűs országkódja.
- `CartId`: az összeállított tételek egytől induló sorszáma.
- `ItemCode`, `Quantity`: az ERP Excel-exporttal közös cikkcsere-, törlés-,
  összevonási és rendezési szabályok szerinti SKU és mennyiség.
- `OrignalSelPrc` (az API által megadott írásmóddal) és `SelPrc`: mindkettő
  a rendelés aktuális nagyker/disztribútori árlistájának ára, nem a rendelési
  sorban korábban mentett ár. Cikkcserekor az új cikk aktuális ára érvényes.
- A gyűjtő egyben, gyűjtő SKU-ként kerül át. Mennyisége a gyűjtők száma;
  egységára a modell aktuális ára × a gyűjtőben lévő darabok száma.
  Hiányzó/nem egyértelmű/nem pozitív ár vagy hiányzó gyűjtőtartalom hibát jelez.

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
