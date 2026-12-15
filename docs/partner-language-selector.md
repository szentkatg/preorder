# Partnerportál nyelvválasztó

A belépőoldal, a belépés utáni értesítés/szezonválasztás és a rendelési oldalak
közös `partner-language-picker` Blade-komponenst használnak. A kiválasztott
nyelvhez helyi SVG-kép jelenik meg a natív nyelvválasztó mellett: HU-hoz magyar,
EN-hez brit zászló. A megjelenítés nem igényel zászlóemojit támogató betűkészletet,
külső képszolgáltatást vagy új JavaScript-függőséget. A lenyíló listában a
nyelvkódok szerepelnek, az eredeti Livewire nyelvváltás és súgólink megmarad.

A kép dekoratív (`alt=""`, `aria-hidden="true"`), a mezőnek fordított felirata és
akadálymentes neve van. A natív mező billentyűzettel és mobilon is kezelhető.
Nyelvváltáskor az új választás szerveroldali visszaigazolásával a zászló is frissül.
Az ismeretlen vagy hiányzó nyelvhez helyi földgömb-SVG tartozik; nyelvkódból
nem képezünk tetszőleges fájlelérési utat.

A képek a `public/images/flags` mappában vannak. A változás nem érint adatbázist,
nyelvi jogosultságot vagy szezonválasztást; nincs új migráció vagy frontendbuild.
A telepítéskor a három SVG-t és a Blade-fájlokat is frissíteni kell.
