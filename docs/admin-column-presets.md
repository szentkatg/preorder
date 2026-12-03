# Névvel mentett oszlopnézetek

Az admin listák eszköztárában az **Oszlopnézetek** menü akkor jelenik meg,
ha a lista oszlopai kapcsolhatók vagy átrendezhetők.

- **Aktuális nézet mentése új néven**: név (legfeljebb 100 karakter) és
  opcionális megjegyzés (legfeljebb 1000 karakter) megadásával saját mentést készít.
- **Oszlopnézet betöltése**: az adott lista saját és más felhasználók által
  elmentett nézetei választhatók. Más mentése mellett a készítő neve is látszik;
  a megjegyzés betöltés előtt megtekinthető.
- **Saját nézet felülírása / átnevezése**: a saját mentés nevét és megjegyzését
  módosítja, az oszlopbeállításait pedig a jelenleg alkalmazott nézettel felülírja.
- **Saját nézet törlése**: megerősítés után csak a saját mentést törli.

Más mentéséből betöltés, majd új néven mentés készít saját példányt. Ez nem
változtatja meg az eredetit. Még szuperadmin sem írhatja felül más mentését.
Egy felhasználó egy listán egy néven egy nézetet tarthat; a név eleji/végi
szóköz és a kis-/nagybetű nem különbözteti meg a saját neveket.

## Mit tartalmaz?

Az alkalmazott oszlopláthatóságot és – ahol támogatott – sorrendet,
oszlopszélességet és tizedesbeállításokat. Az oszlopválasztóban végzett,
még nem alkalmazott változtatások nem kerülnek bele. Szűrők, keresőszövegek,
kijelölések, lapozás és üzleti adatok nem részei a mentésnek, betöltéskor
sem változnak. A nézet csak azon a listán használható, ahol készült.

Betöltéskor az aktuális lista oszlopdefiníciói és jogosultságai az irányadók:
a megszűnt oszlopok kimaradnak, az új oszlopok alapbeállítással kerülnek be.
Mentésből nem adható hozzá jogosultság vagy egyébként tiltott oszlop.
A betöltött szélesség a böngésző korábbi helyi szélességbeállítását is felváltja.

## Tárolás és telepítés

Az `admin_column_presets` tábla tárolja a tulajdonost, a lista stabil kulcsát,
a nevet, megjegyzést és verziózott JSON-os oszlopbeállítást. Felhasználó
törlésekor saját nézetei is törlődnek. Meglévő nézetek automatikus átemelése
nincs; az eddigi személyes beállítások változatlanul megmaradnak.

Az új migrációt telepítéskor futtatni kell:
`2026_12_03_100000_create_admin_column_presets_table`.
Partnerportál-oldalt, rendelést, árat vagy jogosultság-hozzárendelést nem módosít.
