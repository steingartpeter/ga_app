# Megrendelői döntések, átvezetésre várnak

Döntés dátuma: 2026-12-23. Az itt szereplő pontok erősebbek a régebbi specifikációknál. Átvezetés után a pont innen törlendő.

## Beérkeztetés, új cikk, beszerzők (2026-12-24)

A `CLAUDE.md`, a `spec-01` és a `spec-02` már tartalmazza. A séma és a kód is ezeket követi:

- **Tulajdonos a fájlban (2026-12-25):** egy fájlban több kamion és több tulajdonos is lehet; a tulajdonost a kollifejléc beszállító-azonosítója adja, a csatorna beállítása szerint.
- **Első elhelyezés:** standard hely nélküli cikk `NEW_PART` helyre kerül, a standard helyet a `trouble_shooter` jelöli ki. Felváltja azt a szabályt, hogy a szabad helyet az első betárolás rendeli a cikkhez.
- **Méretek:** a cikk méreteit és súlyát tároljuk, a tárhelyekét nem. Felváltja a „méretadatot nem tartunk nyilván” döntést.
- **Új szerepkörök:** `purchaser` és `purchasing_manager`.

## Leltár (későbbi modul)

- **Éves leltár:** a teljes raktárra szól. Megkezdése előtt minden készletmozgást le kell zárni, és minden raktárhelyet leltári blokkal kell ellátni.
- **Évközi leltár:** a váratlan készleteltérések standard kezelése, mindig pontosan egy raktárhelyre szól; egy napon több is lehet. Csak az érintett hely kap blokkot.
- Leltári blokk alatt álló készlet nem foglalható és nem mozgatható.

## Rendelésfeldolgozás (későbbi modul)

- Az SFTP-n érkezett rendelésfájlokat a rendszer beállított időpontban összesíti, majd automatikusan feldolgozza; a készlet hozzárendelése ekkor történik.
- Minden rendelésnek van tervezett kiszállítási napja; a komissiózás ezen a napon jöhet létre rá.
- Az ütemezés munkanaptárat használ. A zárt napokra (hétvége, éves leltár napja) nem kerülhet rendelés, az akkor esedékes a következő nyitott napra tolódik, `BACK_ORDER` állapot nélkül. Példa: a péntek délutáni, esti és hajnali rendelések hétfőre kerülnek.
- Csak teljes mennyiség szállítható. Ha a rendelés bármely tételére nincs elég készlet, a teljes rendelés `BACK_ORDER` állapotba kerül, nem foglal készletet, és nyitva marad.
- A korábbi backorderek elsőbbséget élveznek az új rendelésekkel szemben, a legrégebbivel kezdve. Az új rendelés akkor is vár, ha a készlet neki elég lenne, de a régebbi backorderhez kevés.
- Az ilyen, elsőbbség miatt visszatartott rendeléseket a rendszer felismeri, és értesíti a kijelölt felhasználókat (pl. `warehouse_manager`). A raktárvezető egyedi esetben felülbírálhatja a sorrendet.
- **Értesítések:** a helyi dolgozók (pl. `warehouse_manager`) a felületen, listában látják a visszatartott rendeléseket és a backordereket; ezek figyelése az ő felelősségük. Külső érintett csak SFTP-fájlt kap: a tulajdonos közvetlenül, a vevőt a tulajdonos értesíti. E-mail nincs.

- **A megrendelési fájl szerkezete** (mintafájl, 2026-12-25): pontosvesszős CSV, egy fejlécsorral. Mezői: `OrderDate` (dátum és időpont), `ShipToParty` (vevő), `PickingNumber` (a leírás szerint a létrehozás dátuma), `OrderNumber`, `OrderLine`, `Partnumber`, `Quantity`.

## Raktári képernyők

- **Specifikáció (2026-12-27):** `docs/spec-04-raktari-kepernyok.md`, elfogadva. Az éles indulás előtt ezen túl kell még: képernyő a sérült áru zárolt helyre viteléhez, valamint a tárhelyek és tulajdonosok egyszeri betöltése táblázatból.

- **Felhasználóváltás közös böngészőben:** módosító kérést a felület más nevében már nem küld el. Olvasó kérésnél ehhez kiszolgálói ellenőrzés kell (például a várt felhasználó azonosítója fejlécben), mielőtt az első, adatot lekérő raktári képernyő elkészül.

## Nyitott kérdések

1. Hány óráig beérkező rendelés kerülhet még aznapra, és tulajdonosonként eltérhet-e ez a határidő?
2. Az ünnepnapokat és rendkívüli zárva tartást ki tartja karban a naptárban? (javaslat: `warehouse_manager`)
3. Miből derül ki a megrendelés tulajdonosa? A fájlban nincs rá mező. (javaslat: a csatorna adja)
4. Lehet-e egy megrendelésben több tulajdonos cikke? (javaslat: nem)
5. Honnan jön a kért szállítási nap és a szállítási cím? (javaslat: a napot a munkanaptár számolja, a cím a vevő törzsadata)
