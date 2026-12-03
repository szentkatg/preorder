# Cikktörzs törlésvédelme

A termék (modell), szín és SKU nem törölhető, ha:

- a modell `visible_to_partners` jelzője be van kapcsolva (az aktív állapottól és a szezon megjelenítésétől függetlenül); vagy
- bármilyen rendelési sor hivatkozik az érintett SKU-ra, akár rendelt gyűjtő összetevőjeként.

A piszkozat, nulla darabos vagy beküldött rendelési sor egyaránt védelmet jelent.
A láthatóság kikapcsolása csak rendelés nélküli törzselem törlését engedi meg.
A szabály szuperadminisztrátorra is vonatkozik. A rendelés vagy rendelési sor
szabályos törlésének meglévő jogosultságait ez nem módosítja.

Az admin felület egyedi és csoportos törlése érthető hibaüzenetet ad. Csoportosan
előbb minden kijelölt rekord ellenőrzésre kerül; védett tétel esetén egyik sem törlődik.
A felületi jogosultságvizsgálat megmarad. Az SKU-szinkronizálás továbbra is
inaktiválja, nem törli a már nem szükséges SKU-kat.

## Adatbázis-védelem és telepítés

A `2026_12_03_120000_protect_ordered_and_partner_visible_catalog_items` migráció
az `order_items.sku_id` idegen kulcsát CASCADE helyett RESTRICT szabályra állítja,
és három BEFORE DELETE triggert hoz létre (products, colors, skus).
Így közvetlen SQL és szülőből induló termék-/színtörlés sem tüntetheti el a
rendelési sorokat. A triggerek MySQL/MariaDB és a tesztekben SQLite változatban működnek.
Más adatbázismotor esetén a migráció leáll.

Nem módosulnak meglévő törzsadatok, árak, rendelésfejek vagy rendelési sorok.
A telepítő teljes mentést és soronkénti adatlenyomat-ellenőrzést készít; a migráció
pontos tartalmát SHA256 alapján rögzíti, és ellenőrzi a kulcsot, valamint a triggerek meglétét.
A MySQL-felhasználónak ALTER, REFERENCES és TRIGGER jogosultság szükséges.

NAS és teszt: a szokásos `deploy-preorder.ps1` külön
`-PrepareCatalogDeletionGuards` kapcsolóval; éles: a külön `deploy-production.ps1`
ugyanilyen kapcsolóval, csak az ellenőrzött tesztverzió után.
Más séma-előkészítési kapcsolóval nem kombinálható. Mentés és rövid maintenance
szükséges, mert a MySQL DDL nem visszagörgethető tranzakcióval.
A migráció visszagörgetése tudatosan eltávolítja a védelmet; ezt rutinszerűen ne futtassuk.

## A19001W27 adat-helyreállítás, 2026-12-03

Az egyszeri `recover-model-order-lines.ps1` eszköz `Check` módja csak olvas.
Az `Apply` kizárólag az ellenőrzött terv SHA256 azonosítójával futtatható.
A tesztadatbázisban megmaradt rendeléseket üzleti azonosítókkal párosítja,
a terméket/színt/méretet és SKU-t újra azonosítja, és csak hiányzó sorokat szúr be.
Meglévő sorokat nem ír felül, eltérésnél leáll. Mentés, tranzakció, zárolás,
előtte/utána adatlenyomat és privát bizonylat védi a műveletet.

Eredmény: 15 rendelés 27 sora, NEON 101 db, BLACK 150 db visszaállítva.
Az utóellenőrzés 27 azonos sort és nulla hiányzó sort talált; újrafuttatás nem szükséges.
