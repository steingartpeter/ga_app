# Specifikáció 04 – Beérkeztetési és betárolási képernyők

Jelölések a `spec-01` szerint: **[K]** a megrendelő döntése vagy a `CLAUDE.md` előírása, **[F]** feltételezés, **[J]** javaslat. A szakasz vagy táblázat elején álló jelölés az eltérően nem jelölt részekre is érvényes. A **H1–H14** a 6.3 hiánylistájára utal.

Az üzleti szabályokat a `spec-01` és a `spec-02`, a belépést a `spec-03` írja le; itt csak a képernyők, a végpontok és a felület viselkedése szerepel.

## 1. Cél és hatókör

**Cél:** a dolgozó szkenneléssel, kevés érintéssel vegye át és tárolja be az árut úgy, hogy hálózati hiba, lejárt munkamenet vagy dupla szkennelés miatt se keletkezzen kettős könyvelés.

**Hatókörben:**

- kolli átvétele és visszavonása, tételek készletre vétele eltéréssel, a szállítmány átvételének befejezése;
- betárolás standard és `NEW_PART` helyre;
- „nem fér el” jelzés, a rendezése és az ebből induló áthelyezés végrehajtása. Az áthelyezés képernyője azért kell, mert nélküle a cikk mozgása végleg állna;
- új cikk méretei és standard helye;
- áthelyezés közvetlen indítása és új cikk felvétele a törzsbe **[K]**;
- irodai áttekintés: avizók, eltérések, importhibák, újraindítás.

**Hatókörön kívül:** komissiózás, csomagolás, leltár, riportok, zárolás, feloldás, selejtezés, összerendelés felbontása, tárhelyek és csatornák karbantartása.

**Lezárás.** A kollinak nincs lezárt állapota, csak várt vagy átvett. Lezárni a szállítmány átvételét lehet, tulajdonosonként külön értékelve **[K]**.

## 2. Képernyők és jogosultságok

A jogokat a kiszolgáló minden kérésnél ellenőrzi, a menü elrejtése csak kényelem **[K]**. A címek és a beosztás **[J]**.

| # | Képernyő | Cím | Jogosultság | Szerepkör |
|---|---|---|---|---|
| M1 | Szállítmányok | `/m/receiving` | `receipt.confirm` | `warehouse_worker`, `trouble_shooter`, `warehouse_manager`, `admin` |
| M2 | Kollik beolvasása | `/m/shipments/{id}` | `receipt.confirm` | mint M1 |
| M3 | Készletre vétel | `/m/packages/{id}` | `receipt.confirm`; tétel felvétele: `inbound.authorize` | mint M1; felvétel: `trouble_shooter`, `warehouse_manager` |
| M4 | Átvétel befejezése | `/m/shipments/{id}/finish` | `receipt.confirm` | mint M1 |
| M5 | Betárolás | `/m/putaway` | `putaway.confirm`; jelzés: `putaway.report` | mint M1 |
| M6 | „Nem fér el” jelzések | `/m/no-fit`, `/m/no-fit/{id}` | Lista és visszavonás: `putaway.report` vagy `putaway.resolve`; rendezés: `putaway.resolve` és `transfer.start` | Lista: mint M1; rendezés: `trouble_shooter` |
| M7 | Új cikkek | `/m/new-parts`, `/m/new-parts/{id}` | `assignment.create` | `trouble_shooter` |
| M8 | Áthelyezések | `/m/transfers`, `/m/transfers/{id}` | Végrehajtás: `transfer.confirm`; célhely módosítása, lemondás: `transfer.manage` | Végrehajtás: `warehouse_worker`; kezelés: `trouble_shooter`, `warehouse_manager` |
| M9 | Áthelyezés indítása | `/m/transfers/new` | `transfer.start` | `trouble_shooter`, `warehouse_manager` |
| I1 | Beérkezések | `/inbound` | `stock.view` vagy `stock.view_all` | Minden szerepkör, a saját látókörével |
| I2 | Szállítmány adatlapja | `/inbound/shipments/{id}` | Olvasás: mint I1; műveletek: `inbound.authorize`, `inbound.resolve` | Műveletek: `trouble_shooter`, `warehouse_manager` |
| I3 | Kézi avizó | `/inbound/new` | `inbound.authorize` | `trouble_shooter`, `warehouse_manager` |
| I4 | Importfájlok | `/inbound/files`, `/inbound/files/{id}` | Olvasás: mint I1; újraindítás, elvetés: `interface.manage` | Művelet: `admin` |
| I5 | Sikertelen visszajelzések | `/inbound/messages` | Olvasás: `interface.manage` vagy `stock.view_all`; újraindítás: `interface.manage` | Művelet: `admin` |
| I6 | Új cikk felvétele | `/items/new` | `item.manage` vagy `item.manage_all` | `purchaser` a saját tulajdonosaihoz, `purchasing_manager`, `admin` |

- A lehetetlen betárolást a `trouble_shooter` rendezi, az árut a `warehouse_worker` viszi át és igazolja **[K]**. A `trouble_shooter` az áthelyezést nem igazolhatja.
- Tételérték csak I2-n látszik, `inbound.view_value` joggal **[K]**. A mobil képernyők válasza sem tartalmazhatja.
- A korlátozott felhasználó közös szállítmányból csak a saját tulajdonosának adatait látja **[K]**.

## 3. Közös szabályok

### 3.1 Szkennelés

Az olvasó billentyűzetként működik, folyamatos hálózattal **[F]**, és a kód végén Entert küld **[F]**; ezt az 1. szakasz végén valódi eszközzel ki kell próbálni. A többi szabály **[J]**.

- **Ismert korlát:** a nyitott jelszókérő ablak jelszómezőjébe szkennelt kód hibás belépési kísérletnek számít. Az eszközpróbán ellenőrizendő.
- Egyszerre egy szkennelhető mező aktív, ez kapja a fókuszt. Sikeres beolvasás után a következő lépésre kerül, hibánál a mezőben marad, a szöveg kijelölve, így az új szkennelés felülírja.
- A képernyő-billentyűzet a szkennelt mezőnél nem nyílik ki. A „Kézi beírás” gomb kapcsolja be, olvashatatlan kódnál.
- Ha a fókusz elveszett, és nincs nyitott ablak vagy más aktív mező, a beérkező karakterek az aktív szkennelt mezőbe kerülnek.
- A felület a kódot változatlanul küldi: nem alakít nagybetűssé és nem vág le belőle. A tárhely és a kolli kódja pontos egyezést kíván, a cikkszámnál a kis- és nagybetű nem számít.
- Kérés közben érkező szkennelés elvész, erről rövid jelzés szól: „Várja meg az előző művelet végét.”
- **Darabszám:** külön mező számbillentyűzettel, 1 és 99 999 között. Az Enter itt nem könyvel. Ötnél több számjegyet vagy az imént beolvasott kódot a felület nem fogadja el: „Ez vonalkódnak tűnik, nem darabszámnak.” Nagyobb mennyiség több részletben könyvelhető.

### 3.2 Megjelenés és visszajelzés **[J]**

- Mobilon 360 képpont szélességen nincs vízszintes görgetés; a fő gomb alul, teljes szélességben áll. A hosszú cikkszám és megnevezés tördelődik, nem csonkul.
- A mobil fejlécben látszik a bejelentkezett felhasználó neve, mert az eszköz közös lehet.
- Siker és hiba szövegben is megjelenik, nem csak színnel. A siker a könyvelt adatot ismétli meg: „12 db DEMO-100 készletre véve: R-01.”
- Kérés közben a gombok inaktívak, a folyamatjelzés látható.
- A mobil listák 60 másodpercenként a háttérben frissülnek; ez nem számít tevékenységnek. Kitöltött űrlapot frissítés nem ír felül.
- A mobil képernyők kerete adat nélkül töltődik be, az adat JSON-végpontról jön, így lejáratkor helyben kérhető a jelszó. Az irodai lista a kiszolgálón készül, mint a felhasználóké.

### 3.3 Ismételhető műveletek

A `request_id` szabálya **[K]**, a részletek **[J]**.

1. A felület a művelet indításakor egyszer állít elő azonosítót, és a kérést az elküldés előtt a böngésző helyi tárolójába menti a felhasználó azonosítójával együtt. Jelszó és token nem kerül bele.
2. Végleges válasz után a mentett kérés törlődik. Végleges a siker és minden olyan hiba, amelynek a kimenetele biztos.
3. Módosított tartalomhoz mindig új azonosító kell. A többlet megerősítése is módosított tartalom.
4. **Bizonytalan kimenetel** (nincs válasz vagy 500-as hiba): „Nem érkezett válasz, ezért nem tudni, hogy a művelet végbement-e. Ne kezdje elölről.” Az ablak nem zárható be, három gombja van:
   - „Ellenőrzés és ismétlés”: ugyanazt a kérést küldi újra;
   - „Nem ismétlem meg”: a kiszolgáló véglegesen érvényteleníti az azonosítót (`POST /api/requests/cancel`), így a késve megérkező eredeti kérés sem könyvelhet. Ha a művelet már rögzítve van, a felület ezt közli;
   - „Kilépés”: megerősítéssel; a függő kérés megmarad a gazdájának.
5. Az ismétlés eredménye:

| Válasz | A felület teendője |
|---|---|
| Siker | „A művelet rögzítve van.” A friss adatok betöltése |
| Üzleti hiba | A hiba szövege és a friss adatok; a művelet nem könyvelődött |
| 503 `BUSY_TRY_AGAIN` | Semmi nem változott; „Újra” gomb, azonos azonosítóval |
| `REQUEST_ID_REUSED` | „A művelet nem ismételhető. Ellenőrizze a könyvelések listáját.” A mentett kérés törlődik |

6. Újratöltés vagy bezárás után a felület ugyanannak a felhasználónak felkínálja a függő kérést, az időpontjával és ezzel a figyelmeztetéssel: „Mielőtt megismétli, nézze meg, nem végezte-e el már más.” Más felhasználó nem láthatja és nem küldheti el. Függő kérés mellett a kilépés megerősítést kér.
7. Ahol a háttér nem fogad `request_id`-t (méretek, fájl és küldés újraindítása), bizonytalan kimenetelnél a felület az adatot tölti újra, és a tényleges állapotot mutatja.
8. Csak a 6.1 táblázat `request_id`-t fogadó címei menthetők és ismételhetők; a felület a tárolóból olvasott kérést is ehhez a listához méri.
9. A függő kérés ablakának gombjait szkennelés záró Entere nem nyomhatja meg.
10. Ha lemondáskor kiderül, hogy a művelet már rögzítve van, a képernyő sikerként kezeli: üríti a mezőket, és friss adatokat tölt be.
11. Az első raktári képernyőtől az ablak a művelet fajtáját a kérés címéből is kiírja, nem csak a mentett megnevezésből.

### 3.4 Lejárt munkamenet és felhasználóváltás

- **Lejárat [K]:** mobilon a képernyő elhagyása nélkül kér jelszót, majd ugyanazt a kérést küldi újra. Irodában a belépőoldalra lép, onnan vissza.
- **Felhasználóváltás [K]:** módosító kérést a lap más nevében már ma sem küld. Az olvasó kérések védelme **[J]**:
  1. Minden bejelentkezett lapról induló kérés `X-Expected-User` fejlécben küldi a lap felhasználójának azonosítóját, a háttérfrissítés is.
  2. A kiszolgáló a munkamenet betöltése után összeveti a tényleges felhasználóval, még a CSRF-ellenőrzés, a tevékenység feljegyzése és az adatok olvasása előtt.
  3. Eltérésnél 409 `USER_CHANGED` a válasz, adat és a másik felhasználó megnevezése nélkül. Lejárt munkamenetnél továbbra is 401.
  4. Hiányzó vagy hibás fejléc: 422 `INVALID_INPUT` minden védett `/api/` végponton. Kivétel a `GET /api/session`, ahol elhagyható.
  5. A felület eltérésnél a lapot zárolja, a megjelenített adatokat eltávolítja, és csak az „Oldal újratöltése” gombot hagyja meg.
- A fejléc nem jogosultság: a jog és a tulajdonosi szűrő mindig a munkamenetből származik **[K]**.

### 3.5 Hibák kezelése

A kiszolgáló magyar üzenete jelenik meg. Az alábbiaknál a felületnek külön teendője is van **[J]**:

| Kód | Hol | Teendő a felületen |
|---|---|---|
| `PACKAGE_NOT_FOUND` | M2 | Nagy hibaüzenet; jogosultnak „Kolli felvétele” gomb, másnak „Szóljon a trouble shooternek vagy a raktárvezetőnek” |
| `PACKAGE_ALREADY_ARRIVED` | M2 | Nem hiba: „Ezt a kollit már átvették.” A kolli megnyitható |
| `PACKAGE_HAS_RECEIPTS`, `PACKAGE_NOT_ARRIVED` | M2, M3 | A kolli adatainak újratöltése |
| `ITEM_NOT_ON_NOTICE` | M3 | `known_item` igaz: tétel felvétele a jogosultnak. Hamis: „Ismeretlen áru jelzése” gomb |
| `ITEM_AMBIGUOUS` | M3, M5, M7 | Megáll, könyvelés nincs; a törzsadatot javítani kell |
| `SURPLUS_NOT_CONFIRMED` | M3 | Megerősítő ablak a várt, az eddig átvett és az új összes darabbal |
| `LOCATION_NOT_FOUND`, `LOCATION_WRONG_TYPE`, `LOCATION_NOT_USABLE`, `LOCATION_STATUS_NOT_ALLOWED` | Minden helymező | Fókusz a helymezőn, más tulajdonos megnevezése nélkül |
| `LOCATION_HAS_OTHER_ITEM` | M3, M5, M8 | „A helyen már más cikk áll: DEMO-100. Válasszon másik helyet.” Fókusz a helymezőn, a többi adat megmarad |
| `WRONG_LOCATION` | M5, M8 | A várt hely nagy betűvel; a többi adat megmarad |
| `INSUFFICIENT_STOCK` | M5, M7 | A friss szabad mennyiség betöltése, fókusz a darabszámon |
| `ITEM_HAS_NO_FIT_REPORT`, `ITEM_IN_TRANSFER` | M5, M7 | „A cikk mozgása szünetel”, az ok és az érintett jelzés vagy feladat |
| `LOCATION_NOT_FREE` | M6, M7 | A szabad helyek listája frissül, másikat kell választani |
| `ITEM_HAS_LOCATION` | M7 | A kijelölt hely kiírása és átlépés a betárolásra |
| `NOTICE_STATUS_NOT_ALLOWED`, `REPORT_CLOSED`, `TASK_CLOSED`, `FILE_STATUS_NOT_ALLOWED` | Mind | Más már elvégezte: friss adatok, a művelet gombja eltűnik |

## 4. Mobil képernyők

A mezők és a sorrend a `spec-01` 3.2, 3.3, 3.8 és a `spec-02` 3.4–3.5 szakaszát követik **[K]**, a felület részletei **[J]**.

### 4.1 M1 – Szállítmányok

- Lista: szállítmányazonosító, fuvarozó, rendszám, kezdőnap, tulajdonosok, átvett és várt kollik száma („3 / 12 kolli”). Csak a várt és a folyamatban lévő szállítmányok látszanak, a folyamatban lévők elöl.
- Kereső a rendszámra és a szállítmányazonosítóra. Üres lista: „Nincs várt szállítmány.”
- A sor megérintése megnyitja az M2 képernyőt.

### 4.2 M2 – Kollik beolvasása

**Szkennelés:** kolliazonosító. A mező folyamatosan aktív, egymás után több kolli is beolvasható.

1. Beolvasáskor a kolli átvetté válik, készlethatás nincs. „A 70001 kolli átvéve (4 / 12).”
2. A lista kollinként mutatja az állapotot és a haladást: „12 sorból 8 készletre véve, 4 hátravan.”
3. Átvett kolli megérintése megnyitja az M3 képernyőt. A várt kolli nem nyitható meg készletre vételhez.
4. **Átvétel visszavonása:** az átvett, könyvelés nélküli kollinál, megerősítéssel. Az utolsó kollinál a szöveg: „Ez az egyetlen átvett kolli. A visszavonás után a szállítmány újra várt állapotú lehet.” Az eredményt a kiszolgáló válasza adja, mert nyitott ismeretlenáru-jelzés vagy befejezett avizó mellett az állapot nem áll vissza.
5. **Kolli felvétele** `inbound.authorize` joggal: tulajdonos (a szállítmány avizói közül), kolliazonosító, cikkek, elhagyható számlaszám. A felvett kollit ezután be is kell olvasni.
6. „Átvétel befejezése” gomb: M4. A kollilista fölött áll, görgetés nélkül látszik, amint van átvett kolli **[K]**.

### 4.3 M3 – Készletre vétel

**Fejléc:** kolliazonosító, tulajdonos, haladás. **Szkennelés és kitöltés:** átvételi hely → cikk → darabszám → állapot → igazolás.

| Mező | Szabály |
|---|---|
| Átvételi hely | Szkennelt. Egy helyen egyszerre egy cikk állhat **[K]**, ezért minden könyvelés után újra kell olvasni |
| Cikk | Szkennelt. A kiszolgáló a kolli cikkei között oldja fel; utána látszik a cikkszám, a megnevezés, a várt és az eddig átvett darab. Több beszerzési tétel összesítve jelenik meg |
| Darabszám | Üresen indul, a várt mennyiség nem előtöltött, mert a dolgozónak számolnia kell |
| Állapot | „Ép” az alapérték, „Sérült” választható. Vegyes áru két könyvelés |

- Fő gomb: „Készletre vétel”. Siker után a hely és a cikk is üres, az átvételi hely mezője aktív.
- **Többlet:** „A várt mennyiség 100 db, ezzel 105 db lenne. Számolja újra. Valóban ennyi érkezett?” Gombok: „Vissza a darabszámhoz” (alapértelmezett fókusz) és „Megerősítem a többletet”.
- **Hiány:** nincs teendő, a befejezéskor derül ki.
- **Visszatartott áru:** ha a válasz állapota visszatartott, kiemelt üzenet jelzi: „Az áru visszatartott, nem tárolható be. Tegye félre.” Sérült árunál hasonló szöveg jelenik meg.
- **Ismeretlen áru jelzése:** leírás és darabszám. „Jelzés rögzítve. Az árut elkülönítve tegye le.” Készlethatás nincs.
- **Tétel felvétele** `inbound.authorize` joggal: a beolvasott, ismert cikk nulla várt mennyiséggel kerül a kollira, utána könyvelhető.
- **Továbblépés:** az „Átvétel befejezése” gomb a kolli képernyőjén is elérhető **[K]**. Ha a kolli minden sora kész, a felület ezt kiírja, és felkínálja a vissza a szállítmányhoz és a befejezés lépést.
- **Könyvelések:** a kolli átvételei időponttal, mennyiséggel, hellyel és a dolgozó nevével. Téves darabszámnál a dolgozó a jogosultnak szól, a javítás az I2 képernyőn történik.

### 4.4 M4 – Átvétel befejezése

1. Megjelennek az eltérések: hiányzó kollik, könyvelés nélküli átvett kollik, eltérő tételek, nyitott ismeretlenáru-jelzések. Ha nincs ilyen: „Minden egyezik.”
2. Eltérésnél a gomb szövege: „Befejezés eltéréssel”. Megerősítés: „Ezután új átvétel nem könyvelhető. Biztosan nem várható több áru?”
3. A kiszolgáló a befejezés pillanatában újra értékel, ezért az eredmény eltérhet az előzetes listától.
4. Eredmény tulajdonosonként: „Lezárva” vagy „Eltérés: a jogosult döntésére vár”.

### 4.5 M5 – Betárolás

**Szkennelés:** kiinduló hely → cikk → darabszám → célhely.

1. A kiinduló hely `RECEIVING`, vagy a kijelölés után `NEW_PART`. Beolvasás után látszik a helyen álló, betárolható áru.
2. A cikk beolvasása után nagy betűvel megjelenik a teendő: „Vigye ide: A-01-02”, standard hely nélkül: „Új cikk: vigye bármelyik új cikk helyre”.
3. A darabszám a szabad mennyiséggel előtöltött, csökkenthető.
4. A célhely beolvasása egyben az igazolás, külön gomb nem kell. Kézi beírásnál „Betárolás” gomb kell.
5. Siker után, ha a helyen maradt áru, a képernyő a cikkmezővel folytatja, különben a kiinduló hellyel.

| Eset | Viselkedés |
|---|---|
| Sérült vagy visszatartott áru | A listában látszik, de nem választható: „Csak zárolt helyre vihető” |
| Kivezetett cikk | „A cikk kivezetett, nem tárolható be” |
| Standard hely nélküli cikk `NEW_PART` helyen | „A helyét a trouble shooternek kell kijelölnie” |
| Csak egy része fér el | A tényleges mennyiség betárolása, utána jelzés a maradékra |
| Megszakítás a célhely előtt | Nincs könyvelés, az áru a kiinduló helyen marad |

**„Nem fér el” gomb:** csak `RECEIVING` helyről, standard hellyel rendelkező cikknél. Megkérdezi a nem elférő darabszámot, majd: „Az árut hagyja az átvételi helyen. A cikk minden mozgása szünetel, amíg a trouble shooter nem rendezi.” A befejezéshez a dolgozó újra beolvassa az átvételi helyet.

### 4.6 M6 – „Nem fér el” jelzések

- Lista: cikk, tulajdonos, darabszám, átvételi hely, standard hely, jelző, időpont; a legrégebbi elöl.
- Adatlap: a cikk méretei és súlya, a standard hely készlete és foglalt mennyisége, az akadályok.
- **Rendezés:** célhely kiválasztása a szabad helyek listájából vagy szkenneléssel → összegzés („60 db betárolása, majd a teljes 100 db áthelyezése B-02-01 helyre”) → „Igazolás és áthelyezés indítása”. A betárolás és az áthelyezés indítása egy művelet **[K]**.
- **Visszavonás:** „Az áru mégis elfér”, megerősítéssel. A cikk mozgása újra engedélyezett.
- Ha nincs megfelelő hely, a jelzés nyitva marad.

### 4.7 M7 – Új cikkek

- Lista: `NEW_PART` helyen álló, standard hely nélküli cikkek hellyel, darabszámmal és azzal, hogy a méretek megvannak-e.
- **1. Méretek:** hossz, szélesség, magasság (mm), súly (g); pozitív egész számok, egyszerre kötelezők. A meglévő érték látszik és javítható.
- **2. Hely kijelölése:** új cikk helye → cikk → szabad standard hely, mindhárom szkennelve. A harmadik szkennelés igazol. Az ott álló teljes mennyiség átkerül, a felület ezt előre kiírja.
- Méretek nélkül a 2. lépés nem indítható. A szabad helyek listája segítség; a rendszer helyet nem ajánl.
- Ha a cikkből másik `NEW_PART` helyen is van, siker után megjelenik: „Még 5 db vár az N-02 helyen, betárolással vigye a kijelölt helyre.”

### 4.8 M8 – Áthelyezések

- Lista: nyitott, teljes áthelyezések; a jelzésből indultak elöl **[K]**. Látszik, ki vette fel.
- **Felvétel:** a forráshely szkennelése. Más megkezdett feladata átvehető: „Ezt a feladatot Minta Béla kezdte meg. Átveszi?”
- A képernyő minden felvételi helyet mutat: „A-01-02: 40 db, R-01: 60 db → B-02-01”.
- **Igazolás:** forráshely → cikk → „Minden felvételi hely kiürült” jelölése → célhely. Eltérő darabszám megadható; a teljes mennyiség könyvelődik át, és leltárkérés készül.
- **Célhely módosítása és lemondás** `transfer.manage` joggal. Megkezdett feladat lemondásához a forráshely, jelzésből indultnál az átvételi hely szkennelése is kell.
- Lecserélt célhelynél a dolgozónak előbb igazolnia kell, hogy a korábbi célhely üres.

### 4.9 M9 – Áthelyezés indítása

**Szkennelés:** a cikk standard helye → új, szabad standard hely.

1. A standard hely beolvasása után látszik a cikk, a tulajdonos és az átviendő teljes mennyiség.
2. Az új hely a szabad helyek listájából is választható. Összegzés után az „Áthelyezés indítása” gomb hozza létre a feladatot; a készlet csak az igazoláskor változik **[K]**.
3. A feladatot az M8 képernyőn a `warehouse_worker` hajtja végre.
4. A cikk `NEW_PART` helyen maradt darabjai az áthelyezés után, betárolással kerülnek az új helyre.

## 5. Irodai képernyők

Az elrendezés **[J]**.

- **I1 – Beérkezések:** szállítmányok szűrése állapotra, lapozással; tulajdonos, fuvarozó, érkezett kollik, állapot. Külön szűrő az eltérésre várókra.
- **I2 – Szállítmány adatlapja:** avizók tulajdonosonként, kollik, tételek, átvételek, ismeretlenáru-jelzések, eltérések. Műveletek:

| Művelet | Jogosultság | Feltétel, bevitel |
|---|---|---|
| Kolli, tétel felvétele; ismeretlenáru-jelzés lezárása | `inbound.authorize` | Lezárásnál kötelező megjegyzés |
| Eltérés lezárása | `inbound.resolve` | Eltérés állapot, kötelező megjegyzés, nincs nyitott jelzés |
| Visszaadás átvételre | `inbound.resolve` | Eltérés állapot |
| Átvétel javítása | `inbound.resolve` | Kisebb valós darabszám, kötelező indok; ha a különbség nincs meg az átvételi helyen, a leltározandó hely |
| Meg nem érkezett szállítmány lezárása; visszavonás | `inbound.resolve` | Minden avizó várt állapotú, kötelező szöveg |
| Kézi avizó megszüntetése | `inbound.resolve` | Folyamatban lévő kézi avizó, készletre vett darab nélkül |

- **I3 – Kézi avizó:** előbb a hibás fájlok listája jelenik meg, hogy ne készüljön avizó javítható fájl mellé **[K]**. Utána tulajdonos, szállítmányazonosító, kollik cikkekkel és kötelező számlaszámmal, vagy az eredeti avizó számlaszám nélkül. A felület legfeljebb 100 kollit és 500 tételt fogad.
- **I4 – Importfájlok:** csatorna, fájlnév, érkezés, állapot, próbálkozások. Az adatlapon a hibák próbálkozásonként: sor, mező, kapott érték, üzenet. Újraindítás után: „A fájl a következő ütemezett futáskor kerül sorra.” Elvetéshez indok kell. A fájl nem szerkeszthető **[K]**.
- **I5 – Sikertelen visszajelzések:** tulajdonos, fájlnév, hiba oka, próbálkozások; a sikertelen küldés újraindítható.
- **I6 – Új cikk felvétele:** tulajdonos (csak a látható, aktív tulajdonosok), cikkszám, megnevezés, elhagyható vonalkód. A cikkszám nagybetűssé alakul **[K]**. Az `ITEM_UNKNOWN` hibasorból nyitva a tulajdonos és a cikkszám kitöltött, ha a hibasor tartalmazza. Felvétel után a fájlt az `admin` indítja újra.

## 6. Végpontok

A címek **[J]**. Minden írás CSRF-tokent és – ahol a táblázat jelöli – `request_id`-t kap. A részletes szerződés a `docs/api.md` fájlba kerül.

### 6.1 Írás: a szolgáltatás kész, a végpont hiányzik

| Végpont | Törzs a `request_id` mellett | Szolgáltatás |
|---|---|---|
| `POST /api/shipments/{id}/arrivals` | `package_number` | `ReceivingService::arrivePackage` |
| `POST /api/packages/{id}/undo-arrival` | – | `ReceivingService::undoArrival` |
| `POST /api/packages/{id}/receipts` | `item_code`, `location`, `quantity`, `status`, `surplus_confirmed` | `StockMovementService::receive` |
| `POST /api/notices/{id}/unknown-goods` | `description`, `quantity`, `package_id` | `ReceivingService::reportUnknownGoods` |
| `POST /api/shipments/{id}/finish` | – | `ReceivingService::finishReceiving` |
| `POST /api/shipments` | tulajdonos, azonosító, kollik, eredeti avizó | `NoticeService::createManualShipment` |
| `POST /api/notices/{id}/packages` | kolli adatai | `NoticeService::addPackage` |
| `POST /api/packages/{id}/lines` | `item_code` | `NoticeService::addLine` |
| `POST /api/unknown-goods/{id}/resolve` | `note` | `NoticeService::resolveUnknownGoods` |
| `POST /api/notices/{id}/close`, `/reopen`, `/cancel` | `note`, –, `reason` | `closeDiscrepancy`, `reopen`, `cancelManualNotice` |
| `POST /api/shipments/{id}/close-not-arrived`, `/cancel` | `note`, `reason` | `closeNotArrived`, `cancelShipment` |
| `POST /api/receipts/{id}/correct` | `quantity`, `reason`, `count_location` | `StockMovementService::correctReceipt` |
| `POST /api/putaways` | `source`, `item_code`, `quantity`, `target` | `StockMovementService::putAway` |
| `POST /api/no-fit-reports` | `location`, `item_code`, `quantity` | `reportNoFit` |
| `POST /api/no-fit-reports/{id}/cancel`, `/resolve` | –, `target` | `cancelNoFitReport`, `resolveNoFit` |
| `POST /api/assignments` | `source`, `item_code`, `target` | `assignStandardLocation` |
| `POST /api/transfers` | `item_id`, `target` | `startTransfer` |
| `POST /api/transfers/{id}/pick-up` | `source` | `pickUpTransfer` |
| `POST /api/transfers/{id}/confirm` | `source`, `item_code`, `target`, `source_empty`, `found_quantity` | `confirmTransfer` |
| `POST /api/transfers/{id}/change-target`, `/previous-target-empty` | `target`, `location` | `changeTransferTarget`, `confirmPreviousTargetEmpty` |
| `POST /api/transfers/{id}/cancel` | `source`, `receiving_location` | `cancelTransfer` |
| `POST /api/items` | nincs `request_id`, az ismétlést az egyedi cikkszám szűri; `owner_id`, `item_number`, `name`, `barcode` | `ItemService::create` |
| `POST /api/requests/cancel` | csak a visszavonandó `request_id` | `RequestExecutor::cancel` |
| `PUT /api/items/{id}/dimensions` | nincs `request_id`; négy méret, korábbi értékek | `ItemService::recordDimensions`, H9 |
| `POST /api/inbound-files/{id}/restart`, `/reject` | nincs `request_id`; –, `reason` | `InboundFileService::restart`, `reject` |
| `POST /api/outbox-messages/{id}/restart` | nincs `request_id` | `OutboxService::restart` |

### 6.2 Olvasás

| Végpont | Forrás | Állapot |
|---|---|---|
| `GET /api/shipments` | `InboundOverview` | Kész |
| `GET /api/shipments/{id}` | `InboundOverview` | Kész |
| `GET /api/shipments/{id}/differences` | `InboundOverview::differences` | Kész |
| `GET /api/notices/{id}` | `InboundOverview::notice` | Kész |
| `GET /api/packages/{id}`, `/receipts` | `InboundOverview::package`, `receipts` | Kész |
| `GET /api/packages/{id}/item?code=…` | `PackageItemFinder` | Kész |
| `GET /api/inbound-files`, `/{id}` | `InboundOverview::files`, `fileErrors` | Kész |
| `GET /api/outbox-messages` | `OutboxService::problems` | Kész |
| `GET /api/stock/location?barcode=…` | – | Hiányzik: H3 |
| `GET /api/putaway/target?source=…&code=…` | – | Hiányzik: H3 |
| `GET /api/locations/free?q=…` | – | Hiányzik: H3 |
| `GET /api/new-parts`, `/{id}` (a cikk azonosítója) | – | Hiányzik: H3 |
| `GET /api/no-fit-reports`, `/{id}` | – | Hiányzik: H6 |
| `GET /api/transfers`, `/{id}` | – | Hiányzik: H6 |

A „kész” a szolgáltatásra vonatkozik; az időpontokat ott is át kell alakítani (H8).

### 6.3 Ami a háttérből hiányzik

Elkészült az 1. szakaszban: H1 (a 3–5. szakasz végpontjai kivételével), H2, H7, H8, H10, H13; a 2. szakaszban: H4, H5.

| # | Hiány | Miért kell |
|---|---|---|
| H1 | A készlet-, a beérkeztetési és a küldési modul bekötése a webalkalmazásba, vezérlők, útvonalak | Egyik végpont sem létezik |
| H2 | Várt felhasználó ellenőrzése és a `USER_CHANGED` hibakód a kiszolgálón, a fejléc és a zárolás az `api.js` modulban | 3.4; az első adatot lekérő képernyő feltétele **[K]** |
| H3 | Készletlekérdezések: hely tartalma, a cikk betárolási célja és akadályai, szabad standard helyek, `NEW_PART` helyen álló cikkek | M5, M6, M7 |
| H4 | Egy szállítmány lekérdezése a kollikkal; több állapot szűrése, keresés, összdarabszám | M1, M2, I1, lapozás |
| H5 | Kollinál tulajdonos neve, avizó állapota, szállítmányazonosító; beolvasott kód feloldása a kolliban, a `receive()` szabályaival azonosan | M3: a válasz ma nem tartalmaz vonalkódot |
| H6 | „Nem fér el” jelzések és áthelyezések listája és adatlapja, a helyek vonalkódjával és a nevekkel | M6, M8 |
| H7 | Logikai érték és elhagyható egész szám olvasása a kérésből; összetett lista a kézi avizóhoz | A `Request` osztály ma ezeket nem ismeri |
| H8 | Az időpontok ISO UTC alakban | Az `InboundOverview` és az `OutboxService` ma nyers adatbázis-értéket ad |
| H9 | Ütközésvizsgálat a méreteknél: a korábbi értékek eltérésekor `CONCURRENT_CHANGE` | Ma az utolsó mentés nyer |
| H10 | Menüpont több lehetséges joggal | A menü ma egyetlen jogot kezel |
| H11 | Tulajdonosok listája `inbound.authorize`, illetve cikkfelvételi joggal | I3, I6; a mostani lista `user.manage` jogot kér |
| H12 | A hibás fájlokból kiolvasott számlaszámok | A `spec-02` 3.8 előírja; ma nem tárolt. Addig csak a fájlok listája látszik |
| H13 | Közös felületi modul a szkenneléshez és a függő kérésekhez | 3.1, 3.3 |
| H14 | Teljes kézi avizó 64 KB feletti kéréssel | Nem készül el: az I3 felületi korlátja elég |

Minden új lekérdezés a munkamenet tulajdonosi szűrőjével fut **[K]**.

## 7. Kivételek és egyidejűség

| Eset | Viselkedés |
|---|---|
| Ismeretlen vonalkód | Hibaüzenet, könyvelés nincs, a mező marad aktív |
| Ugyanaz a kolli kétszer beolvasva | Tájékoztatás, a kolli megnyitható, állapota nem változik |
| Cikk kétszer beolvasva | A második a darabszámmezőbe kerülne, a felület elutasítja (3.1) |
| Két dolgozó ugyanazon a kollin | Mindkét könyvelés érvényes; a többletet a kiszolgáló a friss összeggel vizsgálja |
| Más megkezdett kollijának folytatása | Nincs átadás: a kolli bárkinek megnyitható, a könyvelések listája mutatja, mi készült el |
| Átvétel, miközben más befejezte | „A szállítmány átvétele már befejeződött”; a képernyő olvashatóra vált |
| Két jogosult ugyanazon a jelzésen vagy eltérésen | Az első nyer, a második a friss állapotot látja |
| Két új cikk ugyanarra a helyre | Az első nyer, a második másik helyet választ |
| `NEW_PART` helyről a már kijelölt helyre nem fér el a maradék | Jelzés innen nem adható. A dolgozó az árut ott hagyja, és a trouble shooternek szól. A megoldás a standard hely készletének áthelyezése nagyobb helyre (M9), utána a maradék betárolható |
| Átvett áru hálózat nélkül | Offline munka nincs **[F]**; a megkezdett űrlap a hálózat visszatértéig megmarad |

## 8. Elfogadási kritériumok

**Közös alap**

- **AC-114** Adott A felhasználó nyitott lapja, miközben a böngésző sütije már B felhasználóé. Amikor a lap adatot kér le, akkor 409 `USER_CHANGED` a válasz, adat és B megnevezése nélkül, és B munkamenetének utolsó tevékenysége nem változik.
- **AC-115** Adott az AC-114 helyzete. Amikor a válasz megérkezik, háttérfrissítésnél is, akkor a lap adatai eltűnnek, és csak az újratöltés érhető el.
- **AC-116** Adott minden védett `/api/` végpont a `GET /api/session` kivételével. Amikor `X-Expected-User` nélkül hívják, akkor 422, és adat nem változik.
- **AC-117** Adott minden új végpont és oldal. Amikor a szükséges jog nélkül hívják, akkor 403; idegen tulajdonos rekordjánál 404.
- **AC-118** Adott egy elküldött készletre vétel, amelynek válasza elveszett. Amikor a dolgozó az „Ellenőrzés és ismétlés” gombot használja, akkor pontosan egy `RECEIPT` létezik, és a képernyő sikert jelez.
- **AC-119** Adott egy bizonytalan kimenetelű kérés. Amikor az oldalt újratöltik, akkor ugyanaz a felhasználó azonos `request_id`-val ismételheti; más felhasználó nem látja.
- **AC-120** Adott egy lejárt mobil munkamenet kitöltött űrlappal. Amikor a dolgozó igazol, majd megadja a jelszavát, akkor a művelet egyszer könyvelődik, és az űrlapot nem kell újra kitölteni.
- **AC-121** Adott egy kérés 503 válasszal. Amikor a dolgozó újra próbálja, akkor a kérés azonos `request_id`-val megy el.
- **AC-122** Adott bármely mobil képernyő 360 képpont szélességen, 64 karakteres cikkszámmal. Amikor megjelenik, akkor nincs vízszintes görgetés, és minden gomb elérhető.
- **AC-123** Adott a darabszámmező. Amikor 13 jegyű vonalkódot olvasnak bele, akkor a felület elutasítja, és kérés nem indul.
- **AC-124** Adott HTML-kódot tartalmazó megnevezés, leírás vagy fájlnév. Amikor bármely új képernyő megjeleníti, akkor szövegként látszik.
- **AC-125** Adott minden új végpont válasza. Amikor időpontot tartalmaz, akkor az ISO UTC alakú, és a felület `Europe/Budapest` szerint mutatja.

**Átvétel**

- **AC-126** Adott egy várt kolli. Amikor kétszer olvassák be, akkor egyszer válik átvetté, és a második beolvasás a megnyitását kínálja fel.
- **AC-127** Adott egy másik szállítmány kollija. Amikor beolvassák, akkor nem válik átvetté; „Kolli felvétele” gombot csak `inbound.authorize` jogú felhasználó lát.
- **AC-128** Adott egyetlen átvett, könyvelés nélküli kolli. Amikor visszavonják, akkor a szállítmány várt állapotú; ha már van könyvelése, a gomb nem érhető el, és a közvetlen kérés is elutasított.
- **AC-129** Adott egy cikk két beszerzési tétellel, 4 és 3 darabbal. Amikor beolvassák, akkor a képernyő 7 várt darabot mutat, és a darabszámmező üres.
- **AC-130** Adott 100 várt és 90 átvett darab. Amikor 15 darabot igazolnak, akkor megerősítő ablak jelenik meg 100 és 105 darabbal; megerősítés nélkül nincs könyvelés, megerősítve egy új `request_id`-val könyvelődik.
- **AC-131** Adott egy ismert, de a kollin nem szereplő, és egy a törzsben sem szereplő cikk. Amikor beolvassák őket, akkor az elsőnél a tétel felvétele a jogosultnak, a másodiknál az ismeretlen áru jelzése jelenik meg.
- **AC-132** Adott sérültként vagy visszatartottként könyvelt áru. Amikor a válasz megérkezik, akkor a képernyő kiemelten jelzi, hogy nem tárolható be.
- **AC-133** Adott egy dolgozó által megkezdett, 12 soros kolli 8 kész sorral. Amikor másik dolgozó megnyitja, akkor a 8/12 haladást és a korábbi könyveléseket látja, és folytathatja.
- **AC-134** Adott egy hiányos szállítmány. Amikor befejeznék, akkor a hiányzó kollik és az eltérő tételek megerősítés előtt láthatók; utána tulajdonosonként megjelenik az eredmény.
- **AC-135** Adott minden mobil végpont. Amikor bármely felhasználó hívja, `inbound.view_value` joggal is, akkor a válaszban nincs tételérték és pénznem.

**Betárolás és „nem fér el”**

- **AC-136** Adott egy L1-hez rendelt cikk az R helyen. Amikor R-t és a cikket beolvassák, akkor L1 látszik; L2 beolvasásakor nincs könyvelés, L1-nél egy `PUTAWAY` készül.
- **AC-137** Adott egy standard hely nélküli cikk. Amikor betárolnák, akkor a képernyő új cikk helyet kér, és `STORAGE` hely beolvasásakor nincs könyvelés.
- **AC-138** Adott R-en 60 darab, amelyből 20 fér el. Amikor 20-at betárolnak, majd 40-re jelzést adnak, akkor a jelzés 40 darabról szól, és a cikk további betárolása elutasított.
- **AC-139** Adott egy nyitott jelzés. Amikor a `trouble_shooter` szabad helyet választ és igazol, akkor egy tranzakcióban könyvelődik a betárolás és indul az áthelyezés; más szerepkörnek a rendezés gombja nem látszik, a kérése 403.
- **AC-140** Adott egy időközben foglalttá vált célhely. Amikor a rendezést igazolnák, akkor nincs könyvelés, és a szabad helyek listája frissül.
- **AC-141** Adott egy jelzésből indult áthelyezés. Amikor a dolgozó megnyitja, akkor a forráshely és az átvételi hely mennyisége is látszik; igazolás csak a felvétel és a „kiürült” jelölése után lehetséges.
- **AC-142** Adott egy más által megkezdett áthelyezés. Amikor másik dolgozó átveszi, akkor a képernyő előbb megnevezi az eredeti végrehajtót, és az átvétel naplózott.

**Új cikk**

- **AC-143** Adott egy méretek nélküli új cikk. Amikor a `trouble_shooter` megnyitja, akkor a hely kijelölése csak a négy méret mentése után érhető el.
- **AC-144** Adott két `trouble_shooter` ugyanazon a cikken. Amikor mindketten méretet mentenek, akkor a második ütközést jelző választ kap, és az első értékei láthatók.
- **AC-145** Adott egy új cikk két `NEW_PART` helyen. Amikor az egyikről kijelölik a standard helyét, akkor onnan a teljes mennyiség átkerül, és a képernyő megnevezi a másik helyen maradt darabokat.

**Iroda**

- **AC-146** Adott egy `ITEM_UNKNOWN` hibájú fájl. Amikor az admin újraindítja, akkor a fájl feldolgozásra vár, a korábbi hibák láthatók maradnak; ismételt kattintásnál a tényleges állapot jelenik meg.
- **AC-147** Adott egy `owner_user`. Amikor közös szállítmányt vagy fájlt nyit meg, akkor csak a saját tulajdonosának adatait látja, lezárási megjegyzés és elvetési indok nélkül.
- **AC-148** Adott egy eltérésre váró avizó. Amikor a jogosult megjegyzés nélkül zárná le, akkor elutasított; megjegyzéssel lezárul, és egy visszajelzés készül.
- **AC-149** Adott egy 100 darabos átvétel, amelyből R-en már csak 5 darab van. Amikor 90-re javítják, akkor készletmozgás nincs, és a képernyő közli, hogy leltárkérés készült.

**Kiegészítés a megrendelői döntések alapján**

- **AC-150** Adott egy cikk a standard helyén és maradék a `NEW_PART` helyen. Amikor a `trouble_shooter` áthelyezést indít egy szabad helyre, a dolgozó pedig igazolja, akkor a maradék az új helyre betárolható; más szerepkör indítási kérése 403.
- **AC-151** Adott egy beszerző. Amikor a saját tulajdonosához vesz fel cikket, akkor a cikkszám nagybetűs alakban jön létre; idegen tulajdonosnál 404, foglalt cikkszámnál a mezőnél megjelenő hiba a válasz.
- **AC-155** Adott az R-01 hely, amelyen egy tulajdonos DEMO-100 cikke áll. Amikor ugyanannak a tulajdonosnak a DEMO-200 cikkét könyvelnék oda, átvétellel, betárolással `NEW_PART` helyre vagy zárolással, akkor a kérés elutasítva, nincs könyvelés, és a válasz megnevezi a DEMO-100 cikket. Két egyidejű kérésnél is legfeljebb egy cikk kerül a helyre.
- **AC-156** Adott az AC-155 helye. Amikor a DEMO-100 sérült darabjait könyvelik oda, akkor sikeres; amikor a hely kiürült, akkor más cikk is oda könyvelhető.
- **AC-157** Adott egy szállítmány legalább egy átvett kollival. Amikor a dolgozó a szállítmány vagy a kolli képernyőjét megnyitja, akkor az „Átvétel befejezése” gomb elérhető; a szállítmánynál 360×740 képponton görgetés nélkül látszik.
- **AC-152** Adott a betárolás képernyője. Amikor a helyes célhelyet beolvassák, akkor gombnyomás nélkül egy könyvelés készül.
- **AC-153** Adott egy végre nem hajtott, függő készletre vétel. Amikor a dolgozó a „Nem ismétlem meg” gombot választja, akkor nincs könyvelés, és az eredeti kérés későbbi beérkezése sem könyvel; más felhasználó kérése nem vonható vissza.
- **AC-154** Adott a függő kérés ablaka. Amikor vonalkódot olvasnak be, akkor egyik gombja sem nyomódik meg.

## 9. Eltérések a meglévő dokumentumoktól

- Az `api.md` ISO UTC időpontot ír elő, a beérkeztetési lekérdezések ma nem ilyet adnak (H8).
- A `spec-02` 3.8 szerint a felület felkínálja a hibás fájlok számlaszámait; ehhez ma nincs adat (H12).

## 10. Megvalósítás szakaszai

1. **Alap:** H1, H2, H7, H8, H10, H13. Még raktári képernyő nélkül.
2. **Átvétel:** M1–M4, H4, H5; a jogosult gyors műveletei: kolli és tétel felvétele.
3. **Betárolás:** M5–M9, H3, H6, H9. Egyben készül el, mert rendezés és áthelyezés nélkül a jelzés megállítaná a cikket.
4. **Irodai áttekintés:** I1, I2, I4, I6, a H11 cikkfelvételi része. Éles használat előtt kötelező, mert az eltérést itt lehet lezárni.
5. **Kiegészítés:** I3, I5, H11 többi része, H12.

Minden szakasz zöld tesztekkel, biztonsági átnézéssel és a valódi eszközön végzett próbával zárul. A tesztek és az átnézés **[K]**, az eszközpróba **[J]**.

## 11. Megrendelői döntések (2026-12-27) **[K]**

1. A sérült áru zárolt helyre viteléhez közvetlenül e képernyők után, még az éles indulás előtt készül képernyő.
2. Új cikk felvételéhez egyszerű képernyő készül (I6), a 4. szakaszban.
3. A tárhelyek és a tulajdonosok induláskor egyszeri betöltéssel, táblázatból kerülnek a rendszerbe; később adminisztrátori képernyő készül.
4. Betároláskor a célhely beolvasása azonnal könyvel.
5. Az olvasó Entert küld a kód végén; ezt az 1. szakasz végén valódi eszközzel ki kell próbálni.
6. Az áthelyezés közvetlenül is indítható (M9), a 3. szakaszban.

### Nem kért ötletek

Ezek nem részei a hatókörnek:

- hangjelzés vagy rezgés hibás szkennelésnél;
- tárhely- és kollicímke nyomtatása.
