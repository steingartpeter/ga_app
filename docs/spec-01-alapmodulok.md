# Specifikáció 01 – Alapmodulok

Az állítások forrását jelölés mutatja:

- **[K]** követelmény: a megrendelő döntése vagy a `CLAUDE.md` előírása
- **[F]** feltételezés: nem hangzott el, de a specifikáció erre épül
- **[J]** javaslat: tervezési döntés, amely jóváhagyással válik kötelezővé

Ahol egy szakasz vagy táblázat elején áll jelölés, az az eltérően nem jelölt részekre is érvényes.

## 1. Cél és hatókör

**Cél:** olyan törzsadat- és készletalap, amelyben minden darab helye, tulajdonosa és mozgása visszakövethető, és a rendszer akkor is kezeli az eltérést, amikor a készlet átmenetileg máshol van fizikailag, mint a nyilvántartásban.

**Hatókörben:** tulajdonos, cikk, tárhely, összerendelés, készlet és foglalt mennyiség, készletmozgás, betárolás, kétlépéses áthelyezés, zárolás és feloldás, a trouble shooter folyamata.

**Hatókörön kívül, csak csatlakozási pontként:**

| Téma | Csatlakozási pont |
|---|---|
| Beérkeztetés, fájlinterfész | A kolliból való betárolás `RECEIPT` mozgást hoz létre, közvetlenül a célhelyre (3.2). |
| Rendelés | A foglalás a `reserved_quantity` értékét változtatja a `StockMovementService`-en át. |
| Komissiózás | A `PICK` mozgás `STORAGE` → `PACKING`. A szedési feladat figyeli, hogy a hely szedhető-e (3.4). |
| HU, kiszállítás | A HU a készletkulcs része, ebben a specifikációban mindig üres. |
| Leltár | `COUNT_ADJUST` mozgás, a tárhely `COUNTING` állapota és a leltárkérés. |
| Riportok | A készlet, a mozgásnapló és a nyitott feladatok olvasása. |

**[F]** Egy fizikai raktár van, ezért telephelydimenzió nem szükséges.

## 2. Szereplők és jogosultságok

A kód jogosultságot vizsgál, nem szerepkörnevet; az alapértelmezés a tiltás **[K]**. A jogosultságok nevei **[J]**.

| Művelet | Jogosultság | Szerepkör | Forrás |
|---|---|---|---|
| Tulajdonos, tárhely karbantartása | `owner.manage`, `location.manage` | `admin` | K |
| Cikk létrehozása, karbantartása, kivezetése, a hozzárendelt tulajdonosoknál | `item.manage` | `purchaser` | K; a kivezetés J |
| Ugyanez minden tulajdonosnál | `item.manage_all` | `purchasing_manager`, `admin` | K; a kivezetés J |
| Kolli átvétele, betárolás a kolliból | `receipt.confirm` | `warehouse_worker`, `trouble_shooter`, `warehouse_manager`, `admin` | K |
| Betárolás `NEW_PART` helyről; „nem fér el” jelzése | `putaway.confirm`, `putaway.report` | `warehouse_worker`, `trouble_shooter`, `warehouse_manager`, `admin` | K |
| „Nem fér el” jelzés rendezése | `putaway.resolve` | `trouble_shooter` | K |
| Új cikk méreteinek rögzítése, standard hely kijelölése (3.8) | `assignment.create` | `trouble_shooter` | K |
| Áthelyezés indítása | `transfer.start` | `trouble_shooter`, `warehouse_manager` | K |
| Áthelyezés célhelyének módosítása, lemondása | `transfer.manage` | `trouble_shooter`, `warehouse_manager` | K |
| Áthelyezés végrehajtása és igazolása | `transfer.confirm` | `warehouse_worker` | K |
| Összerendelés felbontása | `assignment.release` | `trouble_shooter` | K |
| Áru zárolása és feloldása, tárhely lezárása | `stock.block`, `location.lock` | `warehouse_manager`, `trouble_shooter` | F |
| Zárolás és feloldás igazolása | `transfer.confirm` vagy `stock.block` | `warehouse_worker`, `trouble_shooter`, `warehouse_manager` | K |
| Foglalás és oldása | `stock.reserve`, szerepkörhöz nem rendelhető | Csak az automatikus rendelésfeldolgozás | K |
| Selejtezés | `stock.scrap` | `warehouse_manager` | J |
| Olvasás, a hozzárendelt tulajdonosokra szűrve | `stock.view` | `owner_user`, `purchaser` | K; a `purchaser` J |
| Olvasás, minden tulajdonosra | `stock.view_all` | `admin`, `warehouse_manager`, `warehouse_worker`, `trouble_shooter`, `auditor`, `purchasing_manager` | K; a `purchasing_manager` J |

**Beszerzők [K].** Egy beszerzőhöz több tulajdonos, egy tulajdonoshoz több beszerző tartozhat, így a helyettesítés megoldható. A `purchasing_manager` minden tulajdonos cikkét kezelheti. A hozzárendelést az `admin` végzi, a meglévő `user_owners` táblában **[J]**.

## 3. Folyamat

### 3.1 Alapszabályok

1. Egy cikknek egy standard helye van, és egy standard helyen egy cikk áll **[K]**.
2. Standard helyen csak `AVAILABLE` állapotú készlet lehet **[J]**.
3. Foglalni csak standard helyen álló, `AVAILABLE` készletre lehet. Szabad mennyiség = `quantity − reserved_quantity` **[J]**.
4. A „szabad” nem tárolt állapot, hanem számított. **Szabad standard hely:** `STORAGE` típusú, `ACTIVE` állapotú, nincs összerendelése, nincs készlete, és nincs rá mutató nyitott áthelyezés **[J]**.
5. A cikk vonalkódja két tulajdonosnál azonos lehet. A tulajdonost ezért mindig a kiinduló tárhely vagy a feladat adja, soha nem a cikkszkennelés **[J]**.

### 3.2 Betárolás

**[K, 2026-12-27]** Az alkatrész a kolliból közvetlenül a végleges helyére kerül, és a készlet ezzel a lépéssel jön létre. Az átvételi zónában (`RECEIVING`) csak kollik állnak, alkatrész ott nem könyvelhető. A kolli beolvasása, a várt mennyiség és az eltérések: `spec-02` 3.4.

**Eszköz:** mobil felület vonalkódolvasóval. **Szkennelés:** kolli → cikk → darabszám → célhely. A célhely beolvasása könyvel **[K]**.

| Eset | Elfogadott célhely | Készlethatás |
|---|---|---|
| Ép áru, van összerendelés | Csak a cikk standard helye, a képernyő kiírja | `RECEIPT`: standard hely +n `AVAILABLE` |
| Ép áru, nincs összerendelés | Csak `NEW_PART` hely, lásd 3.8 **[K]** | `RECEIPT`: `NEW_PART` hely +n `AVAILABLE`; összerendelés nem jön létre |
| Sérült áru **[K]** | Csak `BLOCKED` hely | `RECEIPT`: `BLOCKED` hely +n `DAMAGED` |
| Visszatartott áru (3.6) **[J]** | Csak `BLOCKED` hely | `RECEIPT`: `BLOCKED` hely +n `ON_HOLD` |
| Nem fér el a standard helyen | – | Ami elfér, könyvelhető; a többire jelzés, lásd 3.3 |
| A cikknek nyitott „nem fér el” jelzése vagy teljes áthelyezése van | `BLOCKED` helyre a sérült és a visszatartott áru vihető, más nem | Elutasítás: az ép áru a kolliban vár |

- A helyszkennelés csak előzetes ellenőrzés, a döntés a könyvelő tranzakcióban születik **[J]**.
- Megszakításkor nincs könyvelés: az áru a kolliban marad.
- **Betárolás `NEW_PART` helyről:** ha egy új cikkből a hely kijelölése után is maradt áru másik `NEW_PART` helyen, onnan kerül a standard helyre. Szkennelés: `NEW_PART` hely → cikk → darabszám → standard hely; `PUTAWAY`: `NEW_PART` hely −n, standard hely +n.

### 3.3 Trouble shooter: a cikk nem fér el a helyén

**[K, 2026-12-27]** Felváltja a korábbi szabályt, amely a fizikailag meg nem történt betárolás igazolását írta elő. A részletszabályok **[J]**.

**Példa:** „A” a jelenlegi standard hely 40 darabbal, ebből 30 foglalt. A kolliban 60 új darab van, ebből „A”-n csak 20 fér el. „B” egy elég nagy szabad hely. A cellák formája: mennyiség / foglalt.

| # | Ki, mit tesz | Mozgás | A | B | A kolliban, fizikailag |
|---|---|---|---|---|---|
| 0 | Kiindulás | – | 40 / 30 | – | 60 |
| 1 | A dolgozó betárolja, ami elfér | `RECEIPT` 20, A | 60 / 30 | – | 40 |
| 2 | A dolgozó „Nem fér el” jelzést ad a maradék 40 darabra | nincs | 60 / 30 | – | 40 |
| 3 | A trouble shooter kiválasztja B-t, ezzel elindul az áthelyezés | nincs | 60 / 30 | lefoglalva | 40 |
| 4 | A dolgozó átviszi az „A” készletét; közben egy rendelés 10 darabot foglal | nincs | 60 / 40 | lefoglalva | 40 |
| 5 | A dolgozó B-n igazol | `TRANSFER` 60, A → B | 0, felszabadul | 60 / 40 | 40 |
| 6 | A dolgozó a kolliból betárolja a maradékot | `RECEIPT` 40, B | – | 100 / 40 | 0 |

A rendszer így végig azt mutatja, ami fizikailag igaz.

- **A jelzés** a kollihoz, a cikkhez és a standard helyhez kötődik. A darabszáma tájékoztatás a helyválasztáshoz, készlethatása nincs. Cikkenként egy nyitott jelzés lehet; standard hely nélküli cikkre és visszatartott árura nem adható.
- **A rendezés** egy tranzakció: a jelzés `RESOLVED`, és elindul az „A” teljes készletének áthelyezése a 3.4 szerint.
- **Üres standard hely:** ha „A” készlete nulla, nincs mit átvinni. Ekkor az összerendelés a rendezéskor azonnal B-re vált, áthelyezési feladat nélkül, naplózva.
- **Ha nincs elég nagy szabad hely,** semmi nem változik: a jelzés nyitva marad, az áru a kolliban vár.
- **A kolli nem zárható le** készként, amíg a jelzése vagy az abból indult áthelyezés nyitott.
- **Visszavonás:** a jelzés visszavonható, ha az áru mégis elfér, például a polc átrendezése után. Ez a cikk mozgásait is feloldja.

**Mi történik közben:**

| Terület | A jelzés nyitva | Az áthelyezés nyitva |
|---|---|---|
| Szedés indítása „A”-ról | **Szünetel [K]** | **Szünetel.** A várakozás oka látható a feladaton |
| Megkezdett szedés „A”-n | Befejezhető | Nem létezhet: a rendezés elutasítva, amíg van ilyen |
| Meglévő foglalás | Változatlan | Megmarad, az igazoláskor B-re kerül |
| Új foglalás | Engedett | Engedett a teljes szabad mennyiségre, a szedése vár |
| Rendelés lemondása | Engedett | Engedett: a foglalás csökken, a mennyiség nem |
| Ép áru betárolása a cikkből | Vár | Vár, utána B-re megy |
| Sérült áru betárolása `BLOCKED` helyre | Engedett | Engedett |
| Áthelyezés, zárolás, feloldás, selejtezés a cikkre | **Nem indítható [K]** | Nem indítható |
| „A” leltározása | **Nem indítható**; ha már folyik, a rendezés megvárja | **Nem indítható** |
| „B” leltározása vagy más célú használata | Engedett | Nem engedett |

### 3.4 Kétlépéses áthelyezés standard helyek között

A két lépés **[K]**, a további szabályok **[J]**.

**A készlet az igazoláskor könyvelődik, nem az indításkor.** Indításkori könyveléssel a B hely készlete szedhetőnek látszana, mielőtt az áru odaér.

| Időpont | Készlet | Célhely | Összerendelés | Foglalások |
|---|---|---|---|---|
| Indítás | Nem változik | A nyitott feladat lefoglalja; a `locations.owner_id` még `NULL` | A régi helyen marad | A régi készletsoron maradnak |
| Végrehajtás | Nem változik | Foglalt | Régi hely | Új foglalás és lemondás lehetséges |
| Igazolás | A teljes mennyiség átkerül | Megkapja a tulajdonost és a készletet | **Itt vált át** | A teljes, aktuális foglalt mennyiség átkerül |
| Lemondás | Nem változik | Felszabadul | Régi hely | Változatlanok |

**Az indítás feltételei:**

- a forráshelynek van összerendelése és készlete, és nincs `COUNTING` állapotban;
- a forráshelyen nincs megkezdett szedés vagy más nyitott áthelyezés;
- a célhely a 3.1 szerint szabad;
- a mennyiség mindig a teljes készlet, mert a cikknek nem lehet két helye;
- a `LOCKED` forráshely megengedett, például sérült polc kiürítéséhez.

Az indítástól a forráshelyen a mennyiség nem változhat, csak a foglalt mennyiség.

**Igazolás.** A dolgozó a forráshelyet, a cikket, végül a célhelyet szkenneli, és megerősíti, hogy a forráshely kiürült. Több forduló lehetséges, de igazolás csak egy van, a végén. Egyetlen tranzakcióban, ebben a sorrendben:

1. a célhely megkapja a tulajdonost;
2. az összerendelés a célhelyre vált;
3. a `TRANSFER` mozgás átviszi a teljes mennyiséget és a foglalt mennyiséget;
4. a forráshely nullás készletsora törlődik, a `locations.owner_id` értéke `NULL` lesz;
5. a még meg nem kezdett szedési feladatok az új helyre mutatnak, és újra végrehajthatók;
6. a feladat `COMPLETED` állapotba kerül.

**Eltérő darabszám igazoláskor.** A dolgozó jelzi a talált mennyiséget. A rendszer a teljes könyv szerinti mennyiséget viszi át, rögzíti az eltérést, és leltárkérést hoz létre a célhelyre. Készletet a dolgozó nem javít.

**Megszakítás és lemondás:**

| Helyzet | Kezelés |
|---|---|
| Megszakad a munka (műszakvége, eszközhiba) | A feladat `IN_PROGRESS` marad, minden zárolás érvényes. Más dolgozó átveheti. Időtúllépés nem zár le feladatot |
| Az áru a célhelyen sem fér el | A trouble shooter ugyanazon a feladaton új célhelyet ad meg. Az előző célhely akkor szabadul fel, ha a dolgozó igazolta, hogy üres |
| Lemondás `PENDING` állapotban | Készlethatás nélkül lezárul |
| Lemondás `IN_PROGRESS` állapotban | Csak a forráshely szkennelésével igazolt visszarakás után |
| Jelzésből indult áthelyezés lemondása | A fentiek szerint, készlethatás nélkül. A jelzés újra nyitott lesz, mert a maradék még a kolliban vár |

### 3.5 Egyidejűség

**[K]** Zárolási sorrend: tárhelyek, majd készletsorok, növekvő `id` szerint.
**[J]** Kiegészítés: ezután a feladat, az összerendelés és a cikk sora következik. A feladat először zárolás nélkül olvasható a helyek megállapításához; a zárolások után zároló olvasással újra ellenőrizni kell.

| Helyzet | Eredmény |
|---|---|
| Két trouble shooter, két cikk, ugyanaz a szabad hely | Az első igazolás nyer. A második hibaüzenetet kap („A tárhely időközben foglalt lett”), nincs könyvelése, másik helyet választ |
| Két trouble shooter, ugyanaz az új cikk, két hely | Az első igazolás hozza létre az összerendelést, a második elutasítva. Üzenete: „A cikk helye: L1” |
| Két dolgozó, ugyanaz a cikk, ugyanaz a hely | Mindkettő sikeres, a mennyiségek összeadódnak |
| Helykijelölés és áthelyezés-indítás ugyanarra a szabad helyre | A tárhelysor zárolása sorba állítja őket, a második elutasítva |
| Két igazolás ugyanarra az áthelyezésre | A második elutasítva: a feladat már lezárt |
| Ugyanaz a `request_id` ismét | Nincs új könyvelés, a válasz az eredeti eredmény |

A végső védelem a két egyedi kulcs a `location_assignments` táblán **[K]**. Az egyedi kulcs sérülése (1062) üzleti hiba: teljes visszagörgetés és érthető üzenet, automatikus újrapróbálás nélkül **[J]**.

### 3.6 Kivezetés és az összerendelés felbontása

**[K]** Az összerendelés nulla készletnél is megmarad a kivezetésig, és a trouble shooter bontja fel az adminisztráció jelzésére.
**[J]** A kivezetés kétfokozatú, hogy a maradék készlet még eladható legyen.

1. A cikk kezelésére jogosult felhasználó `PHASING_OUT` állapotba teszi a cikket: új avizó nem fogadható, a készlet eladható.
2. Ha a feltételek teljesülnek, a jogosult `DISCONTINUED` állapotot állít be. Ez az adminisztráció jelzése: a cikk megjelenik a trouble shooter „Felbontásra vár” listáján.
3. A trouble shooter a helyszínen ellenőrzi, hogy a hely üres, majd a szkennelésével felbontja az összerendelést.

| Feltétel | `DISCONTINUED` beállítása | Felbontás |
|---|---|---|
| A cikk `DISCONTINUED` állapotú | – | kötelező |
| Nulla készlet `STORAGE`, `NEW_PART`, `PACKING` és `SHIPPING` helyen | kötelező | kötelező |
| Nincs nyitott avizó és rendelés | kötelező | kötelező |
| Nincs nyitott jelzés, áthelyezés, szedés vagy leltár a cikkre és a helyre | kötelező | kötelező |
| Nulla készlet `BLOCKED` helyen | nem feltétel | nem feltétel |

**Hatása:** az összerendelés törlődik, a nullás készletsor megszűnik, a `locations.owner_id` értéke `NULL`. Készletmozgás nincs. Az előzmény az `audit_log`-ban marad.

| Eset | Kezelés |
|---|---|
| Kivezetés alatt álló cikkből van készlet | Eladható és szedhető. A `DISCONTINUED` beállítása elutasítva, a hibaüzenet felsorolja az akadályokat |
| `PHASING_OUT` előtt befogadott avizóra érkezik áru | Szabályos átvétel és betárolás |
| Kivezetett cikkből, vagy `PHASING_OUT` alatt avizó nélkül érkezik áru | A kolliból közvetlenül `BLOCKED` helyre, `ON_HOLD` állapottal. Nem foglalható, és új összerendelést nem hoz létre |
| A cikket újra forgalmazzák | `ACTIVE` állapot. A meglévő összerendelés érvényes; ha már felbontották, a cikk a 3.8 szerint kap új helyet |
| A hely a rendszerben üres, fizikailag nem | Nincs felbontás, leltárkérés készül |

### 3.7 Sérült és zárolt áru

**[K]** Az „egy cikk, egy hely” szabály a standard tárhelyre vonatkozik, a `BLOCKED` helytípus ettől külön áll.
**[J]** A `BLOCKED` hely nem kap összerendelést, ezért nem számít második standard helynek. Egy `BLOCKED` helyen is egyszerre egy tulajdonos egyetlen cikke állhat (4.1).

| Lépés | Mozgás | Készlethatás |
|---|---|---|
| Zárolás indítása (n db) | nincs | A forrás foglalt mennyisége n-nel nő, így nem adható el |
| Zárolás igazolása a `BLOCKED` helyen | `BLOCK` | Forrás: mennyiség −n, foglalt −n; `BLOCKED` hely +n, állapot `DAMAGED` vagy `ON_HOLD` |
| Feloldás indítása | nincs | A `BLOCKED` készletsor foglalt mennyisége n-nel nő |
| Feloldás igazolása a standard helyen | `UNBLOCK` | `BLOCKED` hely: mennyiség −n, foglalt −n; standard hely +n, `AVAILABLE` |
| Lemondás | nincs | A foglalt mennyiség n-nel csökken |

- A zárolás részmennyiségre is szólhat, közben a forráshely szedhető marad.
- Csak szabad mennyiség zárolható. Ha a sérült darabok foglaltak, előbb a rendelési modul oldja a foglalást és jelöli a hiányt.
- A kolli kipakolásakor észlelt sérült áru közvetlenül `BLOCKED` helyre kerül, `DAMAGED` állapottal; külön zárolási feladat nem kell hozzá **[K]**.
- Ha feloldáskor az áru nem fér el a standard helyen, a `BLOCKED` helyen marad. Előbb a standard hely készletét kell nagyobb helyre áthelyezni (3.4), utána oldható fel.
- Összerendelés nélküli `ACTIVE` cikknél a feloldás célja `NEW_PART` hely, onnan a 3.8 szerint folytatódik. `DISCONTINUED` cikk nem oldható fel.
- Ha egy hely teljes készletét kell megállítani, a tárhely `LOCKED` állapotot kap, az áru a helyén marad.

### 3.8 Új cikk első elhelyezése

A folyamat **[K]**, a részletszabályok **[J]**. Minden olyan cikkre érvényes, amelynek nincs standard tárhelye, tehát arra is, amelyikét korábban felbontották **[K]**.

| # | Ki, mit tesz | Mozgás | Hatás |
|---|---|---|---|
| 1 | A dolgozó az árut a kolliból `NEW_PART` helyre viszi, és a hely szkennelésével igazol | `RECEIPT`, `NEW_PART` | A készlet itt keletkezik; az áru fizikailag a trouble shooterekhez kerül |
| 2 | A trouble shooter felveszi a darab hosszát, szélességét, magasságát és súlyát | nincs | Az adat a cikknél tárolódik **[K]** |
| 3 | A trouble shooter kiválaszt egy szabad standard helyet, odaviszi az árut, és a hely szkennelésével igazol | `PUTAWAY`, `NEW_PART` → `STORAGE` | Ugyanabban a tranzakcióban létrejön az összerendelés; a cikk ettől kezdve foglalható és szedhető |

- A méretek a 3. lépés előtt kötelezők: egész milliméter és gramm, nullánál nagyobb érték. A rendszer a méretből nem ajánl helyet és nem számol férőhelyet; a tárhelyek méretét nem tartjuk nyilván.
- A 3. lépés az adott `NEW_PART` helyen álló teljes mennyiséget viszi. Ha a cikkből másik `NEW_PART` helyen is van, az utána szabályos betárolással a már kijelölt helyre kerül.
- Ha a kijelölésig újabb szállítmány érkezik a cikkből, az is `NEW_PART` helyre megy.
- `NEW_PART` helyen álló készlet nem foglalható. Egy helyen egyszerre egyetlen cikk állhat (4.1).
- Ha nincs megfelelő szabad hely, az áru a `NEW_PART` helyen marad.
- Az itt észlelt sérült áru zárolható, `NEW_PART` → `BLOCKED` mozgással.
- `ON_HOLD` és `DAMAGED` áru nem kerül `NEW_PART` helyre, arra a 3.7 érvényes.

## 4. Állapotok és átmenetek

Az állapotok és nevek **[J]**; a tárhelytípusok **[K]**.

### 4.1 Tárhelytípusok

| Típus | Összerendelés | Tartalom | Foglalható, szedhető |
|---|---|---|---|
| `RECEIVING` **[K]** | nincs | Átvételi zóna: csak kollik, bármennyi és bármelyik tulajdonosé; készlet nem állhat rajta | nem |
| `NEW_PART` **[K]** | nincs | Egy, standard hely nélküli cikk, csak `AVAILABLE` | nem |
| `STORAGE` | egy cikk | Egy cikk, csak `AVAILABLE` | igen |
| `PACKING`, `SHIPPING` | nincs | Egy tulajdonos, több cikk | nem |
| `BLOCKED` | nincs | Egy cikk, `DAMAGED` vagy `ON_HOLD` | nem |

**[K, 2026-12-27] Egy raktárhelyen egyszerre csak egy cikkszám készlete lehet.** A szabály:

- a `NEW_PART` és a `BLOCKED` helyre ugyanúgy érvényes, mint a standard tárhelyre; ezeknél nincs tartós összerendelés, a kiürült hely bármely cikkhez újra használható;
- ugyanannak a cikknek a sérült és visszatartott darabjai állhatnak egy `BLOCKED` helyen;
- foglalt a hely akkor is, ha nyitott feladat miatt más cikk áruja oda tart vagy onnan indul;
- a `RECEIVING` zónára nem vonatkozik, mert ott nincs készlet; a zóna tulajdonosa mindig üres;
- a `PACKING` és a `SHIPPING` hely szabályát a csomagolási modul specifikációja dönti el, mert egy rendelésnek több cikke lehet.

Más cikk áruja esetén a válasz `LOCATION_HAS_OTHER_ITEM`, a helyen álló cikk megnevezésével; más tulajdonos árujánál továbbra is `LOCATION_NOT_USABLE`, megnevezés nélkül.

### 4.2 Átmenetek

| Entitás | Átmenet | Feltétel |
|---|---|---|
| Tulajdonos | `ACTIVE` → `INACTIVE` | Nincs készlete, összerendelése, nyitott feladata, avizója és rendelése |
| | `INACTIVE` → `ACTIVE` | – |
| Cikk | `ACTIVE` → `PHASING_OUT` | – |
| | `PHASING_OUT` → `DISCONTINUED` | 3.6 táblázata |
| | `PHASING_OUT`, `DISCONTINUED` → `ACTIVE` | – |
| Tárhely | `ACTIVE` ↔ `LOCKED` | Lezáráskor nincs rá nyitott áthelyezés. A foglalások megmaradnak, a szedés szünetel, új foglalás és betárolás nincs |
| | `ACTIVE` ↔ `COUNTING` | Csak a leltármodul állítja. Nincs nyitott áthelyezés |
| | `ACTIVE`, `LOCKED` → `INACTIVE` | Nincs készlet, összerendelés és nyitott feladat; átvételi zónánál nincs benne kipakolásra váró kolli |
| | `INACTIVE` → `ACTIVE` | – |
| „Nem fér el” jelzés | `OPEN` → `RESOLVED` | Az áthelyezés elindult, vagy üres standard helynél az összerendelés átkerült |
| | `OPEN` → `CANCELLED` | Az áru mégis elfér |
| | `RESOLVED` → `OPEN` | Az áthelyezést lemondták |
| Áthelyezés | `PENDING` → `IN_PROGRESS` | A dolgozó felvette, és a forráshelyet szkennelte |
| | `IN_PROGRESS` → `COMPLETED` | Célhelyi igazolás |
| | `PENDING`, `IN_PROGRESS` → `CANCELLED` | 3.4 szerint |

A tárhely típusa csak üres, összerendelés és nyitott feladat nélküli helynél módosítható.

### 4.3 Mozgástípusok

| Típus | Honnan → hová | Foglalás | Modul |
|---|---|---|---|
| `RECEIPT` | – → `STORAGE`, `NEW_PART` vagy `BLOCKED` | nincs | Beérkeztetés |
| `PUTAWAY` | `NEW_PART` → `STORAGE` | változatlan | **ez** |
| `TRANSFER` | `STORAGE` → `STORAGE` | vele mozog | **ez** |
| `BLOCK` | `STORAGE`, `NEW_PART` → `BLOCKED` | a feladat foglalása megszűnik | **ez** |
| `UNBLOCK` | `BLOCKED` → `STORAGE`; összerendelés nélküli cikknél `NEW_PART` | a feladat foglalása megszűnik | **ez** |
| `SCRAP` | `BLOCKED` → – | nincs | **ez** |
| `REVERSAL` | az eredeti fordítottja, hivatkozással | az eset szerint | **ez** |
| `PICK` | `STORAGE` → `PACKING` | csökken | Komissiózás |
| `SHIP` | `SHIPPING` → – | a kiszállítási specifikáció szerint | Kiszállítás |
| `COUNT_ADJUST` | ± a számolt helyen | a leltárspecifikáció szerint | Leltár |

A `PACKING` → `SHIPPING` mozgás típusát a kiszállítási specifikáció határozza meg.

## 5. Adatigény

| Entitás | Kötelező adatok | Egyediség és szabály |
|---|---|---|
| Tulajdonos | kód, név, állapot | A kód egyedi |
| Cikk | tulajdonos, cikkszám, megnevezés, állapot; opcionális vonalkód; hossz, szélesség, magasság (mm) és súly (g), a standard hely kijelöléséig üres lehet | Tulajdonos + cikkszám **[K]**, kis- és nagybetűtől függetlenül; a cikkszám betűi létrehozáskor nagybetűssé alakulnak **[K]**; tulajdonos + vonalkód **[J]** |
| Tárhely | vonalkód, típus, állapot; tulajdonos lehet `NULL` | A vonalkód az egész raktárban egyedi |
| Összerendelés | tulajdonos, cikk, tárhely, létrehozó, időpont | Tulajdonos + cikk; tárhely **[K]**. Csak `STORAGE` helyre |
| Készlet | tulajdonos, cikk, tárhely, HU, állapot, mennyiség, foglalt mennyiség | A teljes kulcs egyedi, üres HU esetén is **[K]** |
| Készletmozgás | műveletazonosító, típus, tulajdonos, cikk, tárhely, HU, állapot, **előjeles** mennyiség, hivatkozás, felhasználó, időpont, `request_id`; ok, ahol értelmezett | Műveletenként egy `request_id`. A két helyet érintő mozgás két sor (−n, +n) közös műveletazonosítóval **[J]** |
| „Nem fér el” jelzés | tulajdonos, cikk, kolli, standard hely, a kolliban maradt mennyiség, jelző, állapot | Cikkenként egy nyitott |
| Áthelyezési feladat | fajta (teljes, zárolás, feloldás), tulajdonos, cikk, forráshely, célhely, mennyiség, állapot, indító, végrehajtó, időpontok; 3.3 esetén a jelzés hivatkozása | Standard célhelyre egy nyitott teljes áthelyezés; cikkenként egy nyitott teljes áthelyezés |
| Leltárkérés | tulajdonos, tárhely, cikk, ok, kérő, időpont | A leltármodul dolgozza fel |

**Sémát érintő következmények [J]:**

- A célhely foglalását a nyitott feladat hordozza, nem a `locations.owner_id`. Így a `CLAUDE.md` szabálya (összerendelés és készlet nélkül `NULL`) sértetlen marad.
- „Csak nyitott feladatra egyedi” kulcshoz generált oszlop kell, amely lezárt feladatnál `NULL`. Itt a több `NULL` engedése a kívánt viselkedés.
- Az adatbázis a foglalt célhelyet önmagában nem védi egy betárolástól. Ezt a service ellenőrzi a tárhelysor zárolása után.
- A foglalás változása nem készletmozgás, a mozgásnaplóba nem kerül. A rendelés és a feladat rekordjaiból követhető, de ezt is csak a `StockMovementService` írhatja.
- A `reserved_quantity` a rendelési foglalások és a nyitott zárolási és feloldási feladatok mennyiségének összege. Tesztnek kell egyeztetnie.

## 6. Kivételek kezelése

A korábbi szakaszokban részletezett esetek itt nem ismétlődnek. **[J]**

| Eset | Kezelés |
|---|---|
| Átvételi többlet vagy hiány | A tényleges mennyiség könyvelődik, az eltérést a beérkeztetési modul rögzíti |
| Ismeretlen cikk átvételkor | Nem könyvelhető, amíg a beszerző létre nem hozza a cikket. Az áru fizikailag elkülönítve vár |
| Rossz tárhely szkennelése | Elutasítás, a várt hely kiírásával, könyvelés nélkül |
| Más tulajdonoshoz tartozó hely | Elutasítás: „A tárhely nem használható ehhez az áruhoz”. A másik tulajdonos neve nem jelenik meg |
| `LOCKED`, `COUNTING` vagy `INACTIVE` célhely | Elutasítás az ok megnevezésével |
| Két tulajdonos áruja egyszerre indul ugyanarra az üres `BLOCKED` helyre | A második indítás elutasítva; a nyitott feladat tulajdonosa is számít |
| Nincs elég nagy szabad hely | A jelzés nyitva marad, az áru a kolliban vár. Második hely nem nyitható **[K]** |
| A foglalás és a tényleges készlet eltér szedéskor | Hiányjelzés a komissiózásban, leltárkérés a helyre |
| Hálózati hiba igazoláskor | Az eszköz ugyanazzal a `request_id`-val ismétel |
| Deadlock vagy zárolási időtúllépés | Teljes visszagörgetés, legfeljebb 3 próbálkozás **[K]**, utána „Próbálja újra” üzenet |

## 7. Elfogadási kritériumok

**Törzsadatok és elkülönítés**

- **AC-01** Adott két tulajdonos azonos cikkszámú cikke. Amikor mindkettőt felveszik, akkor mindkettő létrejön; ugyanannál a tulajdonosnál a második felvétel hibát ad.
- **AC-02** Adott T1 tulajdonos összerendelt, nulla készletű helye. Amikor T2 azonos cikkszámú cikkét oda tárolnák be, akkor a kérés elutasítva, és egyik tulajdonos készlete sem változik.
- **AC-03** Adott egy `owner_user`. Amikor idegen tulajdonos cikkét vagy készletét kéri le, akkor 404 a válasz.
- **AC-04** Adott egy készlettel, összerendeléssel vagy nyitott feladattal rendelkező tárhely. Amikor a típusát módosítanák vagy inaktiválnák, akkor a kérés elutasítva.

**Betárolás**

- **AC-05** Adott összerendelés nélküli cikk egy kolliban. Amikor a dolgozó 10 darabot N `NEW_PART` helyre igazol, akkor N 10 darab, összerendelés nem jön létre, és egy `RECEIPT` naplósor (+10) készül; `STORAGE` helyre igazolva a kérés elutasítva.
- **AC-06** Adott L1-hez rendelt cikk. Amikor a dolgozó L2-t szkennel, akkor a kérés elutasítva, és a válasz megnevezi L1-et.
- **AC-07** Adott két új cikk `NEW_PART` helyen és egy szabad standard hely. Amikor két trouble shooter egyszerre jelöli ki, akkor pontosan egy sikerül, a másiknak nincs készlethatása.
- **AC-08** Adott egy összerendelés nélküli cikk két `NEW_PART` helyen. Amikor két trouble shooter egyszerre jelöli ki L1-et és L2-t, akkor egy összerendelés jön létre, a vesztes hely szabad marad, és a második válasz a nyertes helyet nevezi meg.
- **AC-09** Adott egy sikeres betárolás. Amikor ugyanaz a `request_id` újra beérkezik, akkor a készlet nem változik, és a válasz az eredeti eredmény.
- **AC-10** Adott nullára fogyott, `ACTIVE` cikk. Amikor új áru érkezik, akkor a rendszer az eredeti standard helyet írja elő.

**Új cikk és beszerzők**

- **AC-78** Adott egy új cikk 10 darabbal N `NEW_PART` helyen, rögzített méretekkel. Amikor a trouble shooter szabad L1 helyre igazol, akkor N 0, L1 10 darab, és ugyanabban a tranzakcióban létrejön az összerendelés; méretek nélkül a kérés elutasítva.
- **AC-79** Adott egy `NEW_PART` helyen álló készlet. Amikor foglalnák, akkor a kérés elutasítva; ugyanígy, ha a `warehouse_worker` jelölne ki standard helyet, 403 a válasz.
- **AC-80** Adott egy felbontott összerendelésű, újra `ACTIVE` cikk. Amikor áru érkezik belőle, akkor csak `NEW_PART` helyre tárolható be.
- **AC-81** Adott T1-hez és T2-höz rendelt két beszerző. Amikor bármelyikük T1 vagy T2 cikkét módosítja, akkor sikerül; T3 cikkénél 404 a válasz. A `purchasing_manager` mindhárom tulajdonosnál sikerrel jár.

**Trouble shooter**

- **AC-11** Adott A 40/30 és egy kolliban 60 darab, amelyből 20-at betároltak. Amikor a dolgozó a maradék 40 darabra „nem fér el” jelzést ad, akkor a készlet nem változik (A 60/30), és A-ról új szedés nem indítható, a cikkre nem indítható áthelyezés, zárolás vagy leltár; a megkezdett szedés befejezhető.
- **AC-12** Adott az AC-11 állapota és szabad B. Amikor a trouble shooter B-t választja, akkor egy tranzakcióban a jelzés `RESOLVED`, B lefoglalt, és nyitott áthelyezés áll fenn 60 darabra; készletmozgás nem készül.
- **AC-13** Adott, hogy B időközben foglalt lett. Amikor a trouble shooter B-vel rendezné a jelzést, akkor a kérés elutasítva, és a jelzés nyitva marad.
- **AC-14** Adott egy megkezdett szedés A-n. Amikor a trouble shooter rendezné a jelzést, akkor a kérés elutasítva, és a válasz megnevezi az akadályt.
- **AC-15** Adott az AC-12 állapota. Amikor A-ról szedést kezdenének, vagy A-ra vagy B-re leltárt indítanának, akkor mindegyik kérés elutasítva.
- **AC-16** Adott az R átvételi zóna. Amikor T1 és T2 kollijait is ide olvassák be, akkor mindegyik sikeres, a zónának nincs tulajdonosa; alkatrész egyik műveletnél sem könyvelhető R-re.
- **AC-17** Adott az AC-12 állapota. Amikor 10 darabos új foglalás érkezik, majd a dolgozó B-n igazol, akkor B 60/40, A készlet és tulajdonos nélküli, az összerendelés B-re mutat; ezután a kolliban maradt 40 darab csak B-re tárolható be.
- **AC-18** Adott egy `warehouse_worker`. Amikor jelzést rendezne vagy áthelyezést indítana, akkor 403 a válasz.

**Áthelyezés**

- **AC-19** Adott egy elindított áthelyezés. Amikor még nincs igazolva, akkor nincs `TRANSFER` naplósor, és az összerendelés a régi helyre mutat.
- **AC-20** Adott egy nyitott áthelyezés B célhellyel. Amikor más cikket tárolnának B-re, vagy másik áthelyezés célja lenne, akkor a kérés elutasítva.
- **AC-21** Adott egy nyitott áthelyezés. Amikor a dolgozó nem a célhelyet szkenneli, akkor nincs könyvelés, és a feladat nyitott marad.
- **AC-22** Adott egy meg nem kezdett szedési feladat A-ra. Amikor az áthelyezést B-n igazolják, akkor a feladat B-re mutat, és végrehajtható.
- **AC-23** Adott egy `PENDING` normál áthelyezés. Amikor lemondják, akkor a készlet, a foglalás és az összerendelés változatlan, a célhely szabad.
- **AC-24** Adott egy `IN_PROGRESS` áthelyezés. Amikor a forráshely szkennelése nélkül mondanák le, akkor a kérés elutasítva.
- **AC-25** Adott az AC-12 állapota. Amikor a trouble shooter lemondja az áthelyezést, akkor A 60/30, készletmozgás nem készül, B szabad, és a jelzés újra nyitott.
- **AC-26** Adott egy nyitott jelzés olyan cikkre, amelynek A standard helye üres. Amikor a trouble shooter B-t választja, akkor az összerendelés azonnal B-re mutat, A szabad, áthelyezési feladat nem jön létre, és az `audit_log` rögzíti a műveletet.
- **AC-27** Adott 100 darabos áthelyezés. Amikor a dolgozó 97 darabot jelez az igazoláskor, akkor 100 darab könyvelődik át, az eltérés rögzül, és leltárkérés jön létre a célhelyre.

**Kivezetés és felbontás**

- **AC-28** Adott egy cikk 1 darabbal `STORAGE` helyen. Amikor `DISCONTINUED` állapotot állítanának be, akkor a kérés elutasítva, és a válasz megnevezi a készletet.
- **AC-29** Adott nulla készletű `ACTIVE` vagy `PHASING_OUT` cikk. Amikor a trouble shooter felbontaná az összerendelést, akkor a kérés elutasítva.
- **AC-30** Adott minden feltételt teljesítő `DISCONTINUED` cikk. Amikor a trouble shooter a hely szkennelésével felbontja az összerendelést, akkor a hely szabad, készletmozgás nem jön létre, és az `audit_log` rögzíti a műveletet.
- **AC-31** Adott egy `DISCONTINUED` cikk. Amikor árut pakolnak ki belőle, akkor csak `BLOCKED` helyre könyvelhető, `ON_HOLD` állapottal, és nem foglalható.

**Sérült és zárolt áru**

- **AC-32** Adott A 40/30. Amikor 5 darab zárolását elindítják, akkor A 40/35; igazolás után A 35/30, a `BLOCKED` helyen 5 darab `DAMAGED`, és az összerendelés változatlan.
- **AC-33** Adott A 40/30. Amikor 11 darabot zárolnának, akkor a kérés elutasítva.
- **AC-34** Adott T1 készlete vagy nyitott zárolása egy `BLOCKED` helyen. Amikor T2 áruját vinnék oda, akkor a kérés elutasítva.
- **AC-35** Adott egy `LOCKED` standard hely foglalt készlettel. Amikor szednének róla vagy új foglalást tennének rá, akkor a kérés elutasítva, a meglévő foglalás megmarad.

**Integritás**

- **AC-36** Adott tetszőleges, az itt leírt műveletekből álló sorozat. Amikor lefut, akkor minden készletkulcsra a mennyiség egyenlő a naplósorok előjeles összegével, és `0 ≤ foglalt ≤ mennyiség`.
- **AC-37** Adott egy áthelyezés igazolása, amely a tranzakció közben hibára fut. Amikor visszagördül, akkor a készlet, a napló, az összerendelés, a tárhelyek tulajdonosa és a feladat egyaránt az eredeti állapotban van.
- **AC-38** Adott az AC-12 állapota, `IN_PROGRESS` feladattal. Amikor az A hely szkennelése nélkül mondanák le, akkor a kérés elutasítva; szkenneléssel az AC-25 eredménye áll elő.

## 8. Eldöntött kérdések

A megrendelő 2026-12-23-án elfogadta a javaslatokat; ezek **[K]** értékűek.

| # | Döntés |
|---|---|
| 1 | A tárhelyek méretét nem tartjuk nyilván, a cikkekét 2026-12-24-től igen (3.8). A rendszer a szabad helyeket listázza, a megfelelőt a trouble shooter választja ki. |
| 2 | A 3.3 szerinti áthelyezés alatt a cikk szedése teljesen szünetel, az áthelyezési feladat elsőbbséget kap. |
| 3 | A kivezetésnek van köztes, kifutó fokozata (`PHASING_OUT`): új avizó nem fogadható, a maradék eladható. |
| 4 | A zárolt áru itt csak selejtezéssel távozhat, `warehouse_manager` joggal, kötelező indokkal. A tulajdonosnak való visszaküldés a kiszállítási specifikációba kerül. |
| 5 | A kivezetett cikk standard helye felszabadulhat akkor is, ha `BLOCKED` helyen még van belőle. |
| 6 | Áthelyezést a `warehouse_manager` is indíthat, módosíthat és lemondhat. A „nem fér el” jelzés rendezése a `trouble_shooter` joga marad. |
| 7 | A raktár minden szerepköre és az `auditor` minden tulajdonos készletét olvashatja. Az `owner_user` továbbra is csak a hozzárendelt tulajdonosokét. |
| 8 | A nyitott „nem fér el” jelzés a cikk minden további mozgását blokkolja, amíg le nem zárják. **[F]** Kivétel a már megkezdett szedés, amely befejezhető, mert különben a jelzés sem lenne lezárható; valamint a kollik átvétele, a sérült áru `BLOCKED` helyre vitele és az új foglalás, mert ezek a standard hely készletét nem mozdítják. |
| 9 | A cikkszámban a kis- és nagybetű nem különböztet meg cikkeket; létrehozáskor (felületen és importnál is) nagybetűsre alakul. |
| 10 | Átvételt és betárolást a raktári dolgozó és minden nála magasabb jogú szerepkör végezhet. |
| 11 | A megkezdett áthelyezés lemondásához a forráshelyet szkennelni kell. A 2026-12-27-i döntés óta jelzésből indult áthelyezésnél sincs másik felvételi hely. |
| 12 | Leltározott (`COUNTING`) helyen álló készlet nem foglalható. |
| 13 | Standard hely nélküli cikk a `NEW_PART` zónán át kap helyet, amelyet a trouble shooter jelöl ki (2026-12-24). |
| 14 | A cikkeket a beszerzők kezelik a hozzájuk rendelt tulajdonosoknál, több a többhöz kapcsolattal; a `purchasing_manager` minden tulajdonosnál (2026-12-24). |
| 15 | Az átvételi zónába csak kollik kerülnek; a készlet a kolliból való betároláskor, közvetlenül a célhelyen keletkezik (3.2, 2026-12-27). |
| 16 | A helyén el nem férő áru a kolliban marad, amíg a trouble shooter nagyobb helyet nem ad; meg nem történt betárolás nem könyvelhető (3.3, 2026-12-27). |
| 17 | A kolliban talált sérült áru közvetlenül zárolt helyre kerül (3.7, 2026-12-27). |

### Nem kért ötletek

Ezek nem részei a hatókörnek:

- nyitókészlet betöltése külön mozgástípussal az induláskor;
- figyelmeztetés a régóta nyitott áthelyezésekre és jelzésekre;
- összerendelés áthelyezése nulla készletnél jelzés nélkül, várható nagyobb szállítmány előtt.
