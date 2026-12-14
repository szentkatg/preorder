# Rendelési hivatkozási számok

A rendelés hivatkozása legfeljebb 12 karakter (`orders.reference_number VARCHAR(12)`).
Új rendelésnél a partnerportál és az admin felület szerkeszthető alapértéket ajánl:
`PR` + a partnerkód első 7 karaktere + 3 jegyű sorszám, például `PRP000035001`.
Rövid numerikus partnerkód a szokásos P + hat számjegy alakra egészül ki.

A számozás partnerenként, minden szezonon, címen, márkán és rendelőlapon átívelően
folyamatos. Ha két partner első hét karaktere egyezik, közös számlálót használnak,
így a csonkolás nem okoz azonos új hivatkozásokat. Az ajánlat megjelenítése nem
foglal számot. Mentéskor tranzakció és zárolt számláló foglalja le: párhuzamos
ablakok azonos ajánlata esetén a második rendelés a következő szabad számot kapja.
A lefoglalt szám törölt rendelés után sem használható újra. 999 után hibaüzenet
jelenik meg, nincs átfordulás vagy csonkolás. Az egyedi, kézzel megadott hivatkozások
továbbra is használhatók, a meglévő rendelési kontextus egyediségének megtartásával.

## Meglévő rendelések átállítása

A `2026_12_14_100000_limit_order_references_and_assign_partner_numbers` migráció
minden `LEGACY-<szám>` hivatkozást és minden 12 karakternél hosszabb hivatkozást
PR-esre alakít, rendelésazonosító szerint növekvő sorrendben. A már meglévő PR-es
számokat kihagyja. A rövid egyedi hivatkozások változatlanok. A partner-, cím-,
rendeléstípus-, státusz-, sordid-, tétel- és időbélyegadatok nem változnak.

Az `order_reference_changes` tábla megőrzi a régi–új megfeleltetést; a korábbi
eseménynaplók és API-kérések történeti pillanatképei változatlanok. Az ERP-ben
már létrejött rendelés hivatkozása nem változik: az új számmal történő újraküldés
új ERP-rendelést eredményezhet, ezért az átállítás előtt az ERP-t ellenőrizni kell.
A korábban letöltött rendelőlapok F1 celláját is az új hivatkozásra kell javítani,
vagy az import előnézetben kell megadni az új számot.

Telepítés előtt célkörnyezetenként adatbázismentés és a rendelésmódosítások
leállítása szükséges (admin, partner, import, worker/API-küldés is). A migrációt
a szokásos rutintelepítés nem engedélyezi automatikusan; külön, pontos séma-előkészítés
szükséges. Az átállítási terv írás nélkül lekérdezhető:

```sh
php artisan orders:reference-plan
php artisan orders:reference-plan --json
```

Telepítés után az elmentett megfeleltetés:

```sh
php artisan orders:reference-plan --applied --json
```

A migráció előre ellenőrzi a partnerkódokat és a számtartományt. Visszagörgetés
csak akkor megengedett, ha az átírt rendelések hivatkozásait azóta nem módosították;
a később létrehozott rendelések hivatkozásai ilyenkor is megmaradnak.
