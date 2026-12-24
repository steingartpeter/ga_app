# Specifikáció 02 – Beérkeztetés

Jelölések a `spec-01` szerint: **[K]** a megrendelő döntése vagy a `CLAUDE.md` előírása, **[F]** feltételezés, **[J]** javaslat. A szakasz vagy táblázat elején álló jelölés az eltérően nem jelölt részekre is érvényes. A **[J, 8a]** alakú jelölés a 8. szakasz még megválaszolatlan kérdésére utal.

## 1. Cél és hatókör

**Cél:** a tulajdonos előzetes adata (avizó) és a ténylegesen átvett áru összevetése úgy, hogy készletet csak az átvétel hozzon létre, és minden eltérés látható, lezárt és visszajelzett legyen.

**Hatókörben:** bejövő fájl, avizó, tényleges átvétel `RECEIVING` helyre, átvétel javítása, lezárás, visszajelzés a tulajdonosnak.

**Hatókörön kívül, csak csatlakozási pontként:**

| Téma | Csatlakozási pont |
|---|---|
| Betárolás | Az átvett készlet a `RECEIVING` helyen áll, onnan a `spec-01` 3.2, standard hely nélküli cikknél a 3.8 viszi tovább. |
| Sérült áru elkülönítése | `DAMAGED` és `ON_HOLD` készlet zárolási feladattal kerül `BLOCKED` helyre (`spec-01` 3.7). |
| Cikk kivezetése | A modul válaszol arra, van-e nyitott avizó a cikkre (3.6). |
| Leltár | Leltárkérés, ha a téves átvétel már nem könyvelhető vissza (3.7). Az éves leltár előtt nem maradhat folyamatban lévő átvétel (4.2). |
| Rendelésfájl, HU-adatfájl | Ugyanezt a csatornát, fájlnyilvántartást és outboxot használhatja; a tartalmukat saját specifikáció írja le. |
| Riportok | Az avizó, az átvétel és az interfészhibák olvasása. |

## 2. Szereplők és jogosultságok

A jogosultságok nevei **[J]**. A `receipt.confirm` már létezik, a többi új.

| Művelet | Jogosultság | Szerepkör | Forrás |
|---|---|---|---|
| Kolli átvétele, tételek készletre vétele, ismeretlen áru jelzése, átvétel befejezése | `receipt.confirm` | `warehouse_worker`, `trouble_shooter`, `warehouse_manager`, `admin` | K |
| Avizó nélküli áru engedélyezése: kézi avizó, nem avizált cikk felvétele | `inbound.authorize` | `trouble_shooter`, `warehouse_manager` | K |
| Eltérés lezárása, visszaadás átvételre, téves átvétel javítása, avizó visszavonása | `inbound.resolve` | `trouble_shooter`, `warehouse_manager` | K; a visszavonás J |
| Csatorna beállítása, hibás fájl újraindítása vagy elvetése, sikertelen küldés újraindítása | `interface.manage` | `admin` | J |
| Avizók és fájlhibák olvasása, minden tulajdonosra | `stock.view_all` | A raktári szerepkörök, `admin`, `auditor`, `purchasing_manager` | J |
| Avizók és fájlhibák olvasása, saját tulajdonosra | `stock.view` | `owner_user`, `purchaser` | J |

A fájlfeldolgozás és a küldés felhasználó nélküli CLI-folyamat. Naplósorában a felhasználó üres, ezt az `audit_log` engedi. **[J]**

## 3. Folyamat

### 3.1 Bejövő fájl

Eszköz és szereplő: ütemezett CLI-folyamat, zárral védve a párhuzamos futás ellen **[K]**. Készlethatás egyik lépésben sincs **[K]**.

| # | Lépés | Szabály |
|---|---|---|
| 1 | Csatorna kiválasztása | A csatorna egy vagy több engedélyezett tulajdonoshoz tartozik **[J]**. A tétel tulajdonosát a cikkszám azonosítójában lévő jelölés adja **[K]**, de csak a csatornán engedélyezett tulajdonos fogadható el **[J]**. Típus: SFTP, FTP(S) vagy helyi mappa. |
| 2 | Teljesség ellenőrzése | Csatornánként egy módszer. **Átnevezés:** csak a megadott mintára illeszkedő név kész, például `*.csv`, de nem `*.tmp`. **Stabil méret:** két egymást követő futásnál azonos méret és módosítási idő **[J]**. |
| 3 | Letöltés | Helyi, generált névvel az `inbound` mappába. Az eredeti név csak adatként tárolódik, útvonalban nem szerepel **[K]**. |
| 4 | SHA-256 és nyilvántartásba vétel | Lásd a duplikáció táblázatát. |
| 5 | Távoli fájl eltávolítása | Csak a helyi nyilvántartásba vétel után: törlés vagy áthelyezés a távoli archívumba, csatornánként beállítva **[J]**. Sikertelen törlésnél a fájl újra letöltődik, és az azonos lenyomat kiszűri. |
| 6 | Feldolgozás | `inbound` → `processing`, értelmezés, majd validálás és avizó írása egyetlen tranzakcióban. |
| 7 | Lezárás | Siker: `archive`. Hiba: teljes visszagörgetés, majd külön tranzakcióban a hibák rögzítése, a fájl az `error` mappába kerül. |

**Megszakadás [J].** Az avizó és a fájl `PROCESSED` állapota együtt véglegesül, ezért az adatbázis az irányadó, a mappa csak követi. Újrainduláskor a `PROCESSING` állapotban maradt fájl elölről feldolgozható; a már `PROCESSED` fájlnál csak az áthelyezés pótlandó.

**Duplikációvédelem.** A két szint **[K]**, a részletek **[J]**.

| Mi érkezik | Eredmény |
|---|---|
| Azonos lenyomat, az eredeti `PROCESSED` | Nem dolgozza fel, a beérkezés naplózva |
| Azonos lenyomat, az eredeti `FAILED` vagy `REJECTED` | Az eredeti rekord újraindul, új rekord nem jön létre |
| Azonos lenyomat, az eredeti `RECEIVED` vagy `PROCESSING` | Nincs teendő |
| Más lenyomat, de legalább egy számlája már szerepel a rendszerben | A teljes fájl `FAILED`, `INVOICE_DUPLICATE`; a meglévő avizó változatlan **[K]** |

### 3.2 Formátum és validálás

**Szerkezet [K].** Egy fájl egy fizikailag beérkező kamion (szállítmány) csomaglistája, coli lista. Két sortípusa van:

| Sortípus | Tartalom |
|---|---|
| Csomagfejléc | A feladó, a beszállítói számla adatai és a csomag azonosítója |
| Csomagtétel | A csomagban lévő egy-egy cikkszám és mennyiség |

A pontos mezők, a kódolás és az elválasztó a mintafájl megérkezéséig nyitottak **[8a]**. Addig a következő szabályok érvényesek **[J]**:

| Adat | Kötelező | Szabály |
|---|---|---|
| Feladó és beszállítói számla száma | igen | Minden csomagfejlécben szerepel **[K]**. Egy kamionon több számla lehet, egy számla több csomagnál ismétlődhet **[K]**. Más fájlból vagy kézi avizóból már ismert számla nem fogadható **[K]** |
| Csomagazonosító | igen | A fájlban egyedi |
| Cikkszám, benne a tulajdonos jelölésével | igen | A jelölés helye és alakja a mintából derül ki **[8a]**. Egy kamionon több tulajdonos cikke is lehet **[K]**. Nagybetűsre alakul **[K]**; több csomagban is szerepelhet, egy csomagban egyszer |
| Mennyiség | igen | Csak számjegyek, 1 és 2 147 483 647 között; `10,0` és `1e3` hibás |
| Várható nap | nem | Érvényes dátum |

Tétel nélküli csomagfejléc és fejléc nélküli csomagtétel szerkezeti hiba.

**Hibakezelés [J].** A validálás nem áll meg az első hibánál. Minden hiba tartalmazza a sor számát, a mezőt, a kapott értéket, a hibakódot és a magyar üzenetet. Szerkezeti hibánál (kódolás, hiányzó oszlop, üres fájl, méretkorlát) csak fájlszintű hiba készül. A fájlméret és a sorok száma korlátozott, alapértelmezés 5 MB és 2000 sor, mert az elfogadás minden érintett cikket zárol.

| Üzleti hiba | Kód | Jellemző javítás |
|---|---|---|
| Ismeretlen cikkszám; a teljes fájl hibára fut **[K]** | `ITEM_UNKNOWN` | A beszerző létrehozza a cikket, utána a fájl újraindítható. A cikk további útja: `NEW_PART` zóna (`dontesek.md`) |
| Kifutó vagy kivezetett cikk **[K]** | `ITEM_NOT_ACTIVE` | A küldő új fájlt ad, vagy a jogosult visszaállítja a cikket |
| Ismeretlen tulajdonosjelölés, vagy a csatornán nem engedélyezett tulajdonos | `OWNER_MISMATCH` | Hibás vagy rossz csatornára küldött fájl, elvetés |
| Már rögzített beszállítói számla **[K]** | `INVOICE_DUPLICATE` | A fájl elvetése; a szükséges módosítás a rendszeren kívül egyeztetve, lásd 3.3 |

**Felületi lista.** Csatorna, érintett tulajdonosok, fájlnév, érkezés, állapot, próbálkozások száma és a legutóbbi hibák. Az admin a `FAILED` fájlt újraindíthatja vagy indokkal elvetheti. A fájl tartalma a felületen nem szerkeszthető: hibás adatnál a küldő ad új fájlt **[J]**. A korábbi próbálkozások hibái megmaradnak. A csak saját tulajdonost látó felhasználó a közös fájlból kizárólag a saját tulajdonosának soraira vonatkozó hibákat látja; a nem azonosítható sorok hibáit csak a `stock.view_all` joggal rendelkezők **[J]**.

### 3.3 Avizó létrehozása és módosítása

- Egy fájl egy szállítmányt hoz létre a csomagokkal együtt, és azon belül **tulajdonosonként egy avizót** `ANNOUNCED` állapotban **[J]**. A szállítmány, a számla és a csomag közös, a tétel mindig egy tulajdonos avizójához tartozik. Így az elkülönítés, a lezárás és a visszajelzés tulajdonosonként működik.
- Egy beszállítói számla csak egyszer kerülhet be **[K]**; a kulcs a feladó és a számlaszám **[J]**. Egyedi kulcs is védi, így két egyszerre feldolgozott fájl közül is csak az egyik sikerül.
- **Módosító és törlő fájl nincs [K].** A módosítást a felek más csatornán intézik; kevés ilyen eset várható.
- A rendszerben a módosítás az átvételkor eltérésként jelenik meg. A tévesen küldött, még meg nem kezdett szállítmányt a jogosult indokkal visszavonhatja; minden avizója `CANCELLED` lesz **[J]**. A visszavont szállítmány számlája foglalt marad, az árut kézi avizóval lehet átvenni az eredeti szállítmányra hivatkozva **[J]**.
- **Feladónál maradt kolli.** Ritka anomália, az alkalmazás nem kezeli külön **[K]**: a kolli a befejezéskor hiányként jelenik meg, és más fájlban nem szerepel újra.

### 3.4 Tényleges átvétel

**Eszköz:** mobil felület vonalkódolvasóval. Az átvétel két külön lépés **[K]**, a részletek **[J]**:

| # | Lépés | Szkennelés | Hatás |
|---|---|---|---|
| 1 | **Kolli átvétele** | Szállítmány kiválasztása → csomagazonosító | A kolli `ARRIVED`. Készlethatás nincs. Az első átvett kolli a szállítmány minden avizóját `RECEIVING` állapotba viszi |
| 2 | **Készletre vétel tételenként** | Kolli → `RECEIVING` hely → cikk → darabszám → állapot (ép vagy sérült) → igazolás | Tételenként önálló `RECEIPT` és tranzakció |

- Egy kolli tételei külön időpontban, több dolgozóval is készletre vehetők. A felület kollinként mutatja a haladást, például „12 sorból 8 készletre véve, 4 hátravan” **[K]**. Ez számított adat, nem külön tárolt állapot.
- A már készletre vett tétel azonnal betárolható, nem vár a kolli többi sorára.
- Tétel csak `ARRIVED` kolliból vehető készletre.
- A tulajdonost az avizótétel adja, nem a cikk vonalkódja. Ha a kolliban két tulajdonosnak is van azonos vonalkódú cikke, a dolgozó a tételek közül választ.
- **Vegyes kolli:** egy `RECEIVING` helyen csak egy tulajdonos készlete állhat **[K]**, ezért a különböző tulajdonosok tételeit külön `RECEIVING` helyre kell könyvelni és tenni.

| Eset | Rendszerválasz | Készlethatás |
|---|---|---|
| Várt áru, teljes vagy részmennyiség | Könyvelés, a képernyő mutatja a várt és az eddig átvett mennyiséget | `RECEIPT`: `RECEIVING` +n `AVAILABLE`, foglalás nincs |
| Több részletben érkező áru | Az avizó `RECEIVING` marad, minden részlet külön átvétel, akár más helyre | Részletenként egy `RECEIPT` |
| Többlet **[K]** | Megerősítést kér, a várt és az új összes mennyiség kiírásával; megerősítve a tényleges mennyiség könyvelődik | `RECEIPT` a teljes tényleges mennyiséggel |
| Hiányzó kolli | A befejezéskor `EXPECTED` állapotban maradt, minden tétele hiány | Nincs |
| A listán nem szereplő kolli | A jogosult felveszi a szállítmányhoz, a tételei nem avizáltak | Felvétel: nincs; készletre vétel: `RECEIPT` |
| Hiány | Átvételkor nincs teendő, a befejezéskor derül ki (3.5) | Nincs |
| Sérült áru | Külön átvétel „sérült” állapottal | `RECEIPT`: +n `DAMAGED`; onnan csak `BLOCKED` helyre vihető |
| Ismert, de az avizón nem szereplő cikk | Elutasítás; `inbound.authorize` joggal nem avizált tétel vehető fel, utána átvehető | A tétel felvétele: nincs; az átvétel: `RECEIPT` |
| Ismeretlen cikk | A dolgozó jelzést ad (leírás, darabszám), az áru elkülönítve vár. A beszerző létrehozza a cikket, a jogosult felveszi a tételt, ezután átvehető | Nincs, amíg a cikk nem létezik |
| Avizó nélküli szállítmány **[K]** | Jogosult kézi avizót hoz létre a tulajdonos, a csomagok és a tételek megadásával. A felület előbb felsorolja a hibás fájlokat | Létrehozás: nincs; átvétel: `RECEIPT` |
| Kifutó cikk, a korábban befogadott avizón szerepel **[K]** | Szabályos átvétel | `RECEIPT`: +n `AVAILABLE` |
| Kifutó cikk nem avizált tételként, vagy kivezetett cikk | A rendszer kiírja, hogy az áru visszatartott | `RECEIPT`: +n `ON_HOLD` |
| Más tulajdonos által használt, nem megfelelő típusú vagy állapotú hely | Elutasítás a `spec-01` 6. szakasza szerint | Nincs |

- Nem avizált tétel várt mennyisége 0, ezért minden darabja eltérésként jelenik meg.
- Ha a szállítmány tulajdonosa nem állapítható meg, az áru nem vehető fel a rendszerbe, amíg a raktárvezető nem tisztázza **[J]**.
- Az üres `RECEIVING` helyet az első könyvelés köti a tulajdonoshoz. Ha két tulajdonos áruját ugyanarra az üres helyre rakták le, a második könyvelés elutasítva, és az árut át kell vinni **[K]** az egy hely, egy tulajdonos szabály miatt.
- Megszakításkor csak az igazolt részletek könyveltek; az avizó `RECEIVING` marad, más dolgozó folytathatja.
- Nyitott „nem fér el” jelzés az átvételt nem akadályozza (`spec-01`, 8. döntés).

### 3.5 Befejezés és lezárás

A lezárás szereplői **[K]**, a részletek **[J]**. A dolgozó a szállítmányra adott „Átvétel kész” művelettel jelzi, hogy több áru nem várható. A rendszer ezután minden tulajdonos avizóját külön értékeli: az egyik lezárulhat akkor is, ha a másik eltérésre vár. A felület előtte kiírja a hiányzó kollikat és a még készletre nem vett tételeket. Készlethatás nincs. **Egyezés:** minden avizált tétel átvett mennyisége egyenlő a várttal, minden darab `AVAILABLE`, nincs átvett nem avizált tétel, nyitott jelzés és leltárra váró javítás.

| Helyzet | Eredmény |
|---|---|
| Egyezés | `CLOSED`, és ugyanabban a tranzakcióban létrejön a visszajelzés outbox sora |
| Eltérés | `DISCREPANCY`: új átvétel nem könyvelhető, az avizó megjelenik az eltérések listáján |
| Jogosult lezárja az eltérést | `CLOSED`, kötelező megjegyzéssel, visszajelzéssel. Nyitott ismeretlenáru-jelzés mellett nem zárható le |
| Mégis érkezik vagy előkerül áru | A jogosult visszaadja `RECEIVING` állapotba |
| A szállítmány egyáltalán nem érkezett meg | A jogosult `ANNOUNCED` állapotból teljes hiánnyal zárja le |

A `CLOSED` végleges. A később érkező árura kézi avizó készül, a később észlelt eltérés a leltár feladata.

### 3.6 Csatlakozás a készletmodulhoz

**Jelenlegi helyzet.** A `StockMovementService::receive()` paraméterként kapja az `$ownerId`, `$itemId` és `$advised` értéket, és saját tranzakciót nyit. A `TransactionManager` az egymásba ágyazást elutasítja, ezért a beérkeztetési modul nem foghatja közre a hívást, két külön tranzakció pedig sértené a `CLAUDE.md` 2. integritási szabályát.

**Csatlakozási pont [J]:** az `InboundGateway` bővítése az `OrderGateway::reserved()` mintájára. A gateway a készletművelet nyitott tranzakciójában fut, saját tranzakciót nem nyit, és a kivétele mindent visszagörget.

| Gateway-művelet | Mikor hívja a készletmodul | Feladata |
|---|---|---|
| `hasOpenNotice` (létezik) | Kivezetés és felbontás, a cikk zárolása után | Van-e `ANNOUNCED`, `RECEIVING` vagy `DISCREPANCY` avizó a cikkre, az átvett mennyiségtől függetlenül |
| Tétel feloldása | Átvétel elején, zárolás nélkül | A tétel azonosítójából megadja a tulajdonost és a cikket |
| Tétel zárolása és ellenőrzése | A cikk és a tulajdonos zárolása után, könyvelés előtt | Zárolja az avizót és a tételt, ellenőrzi az állapotot és a többlet megerősítését, ellenőrzi, hogy a kolli `ARRIVED`; visszaadja az `advised` értékét |
| Átvétel rögzítése | A `RECEIPT` könyvelése után | Létrehozza az átvételi sort, lépteti a tétel mennyiségeit |
| Javítás ellenőrzése és rögzítése | A 3.7 művelete közben | Ugyanez a javításra |

**A `receive()` bemenete.** A kérésből csak az avizótétel azonosítója, a szkennelt hely, a darabszám, az állapot, a többlet megerősítése és a `request_id` jön. A tulajdonost, a cikket és az `advised` értéket a szerver az avizótételből olvassa. A szkennelt cikkkódot a modul a beolvasott csomag tételei között oldja fel tétellé. Egynél több találatnál a dolgozó választ.

- `advised` = igaz, ha a tétel eredete `ADVISED`, vagyis `ACTIVE` cikkre befogadott fájlból származik. `UNADVISED` tételnél hamis, akkor is, ha a cikk éppen `ACTIVE`.
- Az eredet a befogadáskor rögzül, a cikk későbbi állapotváltása nem módosítja.
- Avizált tétel többlete is avizáltnak számít **[J]**.
- A kérés lenyomatába a tétel azonosítója és a többlet megerősítése is beletartozik. A mozgás hivatkozása az avizótétel (`INBOUND_LINE`).

**Zárolási sorrend [J].** Az avizó a meglévő sorrend végére kerül: tárhely → készletsor → feladat → jelzés → összerendelés → cikk → tulajdonos → **avizó → csomag → avizótétel**, mindegyik növekvő `id` szerint. Aki csak az avizót módosítja (befejezés, lezárás), csak azt zárolja.

**Versenyhelyzet a kivezetéssel.** A kapu a cikk sora. Minden művelet, amely a cikkre nyitott avizót hozhat létre (fájl befogadása, kézi avizó, nem avizált tétel), egy tranzakcióban:

1. zárolja az összes érintett cikket növekvő `id` szerint, a `StockLocks` használatával;
2. a zárolás után ellenőrzi a cikkek állapotát és a tulajdonos aktív voltát;
3. ezután zárolja vagy hozza létre az avizót, és véglegesít.

| Sorrend | Eredmény |
|---|---|
| A befogadás zárol előbb | A kivezetés megvárja, majd látja a nyitott avizót, és elutasítja a `DISCONTINUED` beállítását |
| Az állapotváltás zárol előbb | A befogadás megvárja, majd `ITEM_NOT_ACTIVE` hibával elutasítja a fájlt |

A `hasOpenNotice` a cikk zárolása után, `READ COMMITTED` szinten, **zárolás nélkül** olvas. Zároló olvasás felesleges: a lezárás legfeljebb egy ismételhető elutasítást okozhat, téves engedélyt nem. A tulajdonos inaktiválásához hasonló lekérdezés kell tulajdonosi szinten.

### 3.7 Téves átvétel javítása

A napló nem módosítható **[K]**, ezért a javítás ellentétes mozgás. Jogosultság: `inbound.resolve`, indok kötelező **[K]**. A többi részlet **[J]**. Csak `RECEIVING` vagy `DISCREPANCY` állapotú avizó érvényes átvétele javítható.

| Tévedés | Javítás |
|---|---|
| A valós mennyiség nagyobb | Kiegészítő átvétel a különbségre, javítás nem kell |
| A valós mennyiség kisebb (n helyett m) | Mennyiség javítása, lásd lent |
| Rossz cikk, hely, állapot vagy avizó | Javítás m = 0 értékre, majd új, szabályos átvétel |

**Könyvelés egy tranzakcióban, ebben a sorrendben:** `RECEIPT` +m, majd `REVERSAL` −n az eredeti átvételre hivatkozva, ugyanazon a helyen és készletállapottal. Ha m = 0, csak a `REVERSAL` készül el.

- A sorrend lényeges. A séma csak teljes mennyiségű visszakönyvelést enged, ezért fordított sorrendben a már részben betárolt átvétel nem lenne javítható. Így elég, ha a helyen a különbség (n − m) szabad mennyiségként megvan.
- Az új átvétel az eredeti készletállapotot kapja, a cikk állapotából nem számolódik újra.
- Egy átvétel egyszer könyvelhető vissza. A javítás új, érvényes átvételt hoz létre, amely ismét javítható.
- Nyitott „nem fér el” jelzés vagy teljes áthelyezés alatt a javítás elutasítva, mert a cikk ilyenkor nem mozgatható.

**Példa:** 100 darabot könyveltek, a valós mennyiség 90.

| Helyzet | R előtte | Könyvelés | R utána | Átvett mennyiség |
|---|---|---|---|---|
| Még semmit nem tároltak be | 100 | +90, −100 | 90 | 90 |
| 90 darabot már betároltak | 10 | +90, −100 | 0 | 90 |
| 100 darabot tároltak be, a standard hely könyv szerint 10-zel több | 0 | Nincs, leltárkérés | 0 | Könyvelt 100, jelentett 90 |

**Ha a különbség nincs meg a `RECEIVING` helyen,** visszakönyvelés nem lehetséges. A jogosult megadja azt a helyet, ahová a téves mennyiség került; alapértelmezés a cikk standard helye. A rendszer leltárkérést hoz létre oda `RECEIPT_ERROR` okkal, és az átvételi soron rögzíti a leltárra váró különbséget. A készletet később a leltár `COUNT_ADJUST` mozgása javítja. A visszajelzésben már a javított mennyiség szerepel. A leltármodul elkészültéig a kérés nyitva marad.

### 3.8 Egyidejűség és ismétlés

| Helyzet | Eredmény |
|---|---|
| Két dolgozó ugyanazon a tételen | Mindkét átvétel érvényes, a mennyiségek összeadódnak. A többlet vizsgálata a tétel zárolása után, a friss összeggel történik; ha a másik átvétel miatt lett többlet, a második megerősítést kér, és addig nincs könyvelése |
| Ismételt `request_id` | Az eredeti eredmény, új mozgás és mennyiségléptetés nélkül **[K]** |
| Azonos `request_id`, más tartalom | `REQUEST_ID_REUSED` |
| Átvétel, miközben más befejezi vagy lezárja | Az avizó zárolása sorba állítja őket. Ha a lezárás előbb véglegesül, az átvétel elutasítva: „A szállítmány átvétele már befejeződött”. Ha az átvétel, a lezárás a friss mennyiséggel értékel |
| Két lezárás egyszerre | Az első nyer, egyetlen visszajelzés készül |
| Két fájl egyszerre, azonos számlával | Az egyik létrehozza az avizót, a másik `INVOICE_DUPLICATE` |
| Visszavonás és első átvétel egyszerre | Az avizó zárolása sorba állítja őket, a második elutasítva |
| Két javítás ugyanarra az átvételre | A második elutasítva, mert az átvétel már nem érvényes |

**Fájl újrafeldolgozása, miközben már volt átvétel**

| Helyzet | Eredmény |
|---|---|
| `PROCESSED` fájl | Nem indítható újra, azonos tartalommal ismét beküldve sem |
| Hibás fájl, az árut közben kézi avizóval átvették, azonos számlaazonosítóval | Az újraindítás `INVOICE_DUPLICATE` hibát ad, az admin elveti a fájlt |
| Ugyanez, de a kézi avizón más számlaazonosító áll | A rendszer nem ismeri fel, második nyitott avizó jönne létre. Ezért kézi avizónál a beszállítói számla azonosítója kötelező, és a felület felkínálja a hibás fájlokból kiolvasott azonosítókat |

### 3.9 Visszajelzés a tulajdonosnak

Egy visszajelzés készül, lezáráskor, SFTP-n **[K]**; a részletek **[J]**. A lezárás tranzakciója outbox sort ír a kész tartalommal; a küldést külön CLI-folyamat végzi **[K]**. A tulajdonos e-mailt nem kap **[K]**.

- Tartalom tételenként: számlaazonosító, csomagazonosító, cikkszám, várt, összes átvett, ebből sérült és visszatartott mennyiség, lezárás ideje. Nem avizált tételnél a várt mennyiség 0.
- Egy avizóról egy visszajelzés készül, állandó fájlnévvel. Küldés ideiglenes néven, majd átnevezéssel **[K]**.
- Ha a küldés sikerült, de a nyugtázás előtt megszakadt a folyamat, a fájl ugyanazon a néven megismétlődhet. A tulajdonosnak ezt a fájlnév alapján egyszer kell feldolgoznia.
- Sikertelen küldés növekvő várakozással ismétlődik, a korlát után `FAILED`, és megjelenik az interfészhibák között. A lezárást és a készletet nem érinti.
- Visszavont avizóról nem készül visszajelzés.

```csv
szamla;csomag;cikkszam;vart;atvett;serult;visszatartott;lezarva_utc
SZLA-1001;COLI-1;DEMO-100;100;90;0;0;2030-01-15T10:20:00Z
SZLA-1001;COLI-1;DEMO-200;12;13;1;0;2030-01-15T10:20:00Z
SZLA-1001;COLI-2;DEMO-FLAKON-1L;24;24;0;0;2030-01-15T10:20:00Z
```

## 4. Állapotok és átmenetek

**[J]** Minden itt nem szereplő átmenet tiltott.

### 4.1 Bejövő fájl

| Átmenet | Feltétel |
|---|---|
| – → `RECEIVED` | Teljes fájl letöltve, a lenyomat új |
| `RECEIVED` → `PROCESSING` | A feldolgozó felvette |
| `PROCESSING` → `PROCESSED` | Az avizó változásával egy tranzakcióban |
| `PROCESSING` → `FAILED` | Legalább egy hiba, könyvelés nélkül |
| `PROCESSING` → `RECEIVED` | Megszakadt feldolgozás helyreállítása |
| `FAILED` → `RECEIVED` | Újraindítás vagy azonos tartalom ismételt beküldése |
| `FAILED` → `REJECTED` | Az admin elveti, indokkal |
| `REJECTED` → `RECEIVED` | Azonos tartalom ismételt beküldése |

### 4.2 Avizó

| Átmenet | Feltétel |
|---|---|
| – → `ANNOUNCED` | Befogadott fájl vagy kézi avizó |
| `ANNOUNCED` → `RECEIVING` | A szállítmány első kollijának átvétele |
| `ANNOUNCED` → `CANCELLED` | Visszavonás `inbound.resolve` joggal, indokkal |
| `ANNOUNCED` → `CLOSED` | Meg nem érkezett szállítmány, `inbound.resolve` joggal |
| `RECEIVING` → `CLOSED` | „Átvétel kész”, egyezés |
| `RECEIVING` → `DISCREPANCY` | „Átvétel kész”, eltérés |
| `DISCREPANCY` → `RECEIVING` | Visszaadás átvételre |
| `DISCREPANCY` → `CLOSED` | Az eltérés lezárása |
| `RECEIVING` → `CANCELLED` | Csak kézi avizó, ha minden átvételét 0-ra javították |

Nyitott: `ANNOUNCED`, `RECEIVING`, `DISCREPANCY`. **Éves leltár előtt [K]** minden mozgást le kell zárni: nem maradhat `RECEIVING` vagy `DISCREPANCY` avizó. Az `ANNOUNCED` nem akadály, mert nincs mozgása; fájl a leltár alatt is feldolgozható **[J]**.

### 4.3 További állapotok

| Entitás | Átmenetek |
|---|---|
| Átvétel | `VALID` → `REVERSED` (visszakönyvelve); `VALID` → `COUNT_REQUESTED` (leltárra vár, tovább nem javítható) |
| Ismeretlen áru jelzése | `OPEN` → `RESOLVED`: átvették vagy a fuvarozó visszavitte, megjegyzéssel |
| Outbox sor | `PENDING` → `SENDING` → `SENT`; hiba esetén `PENDING`, a korlát után `FAILED`; `FAILED` → `PENDING` kézi újraindítással; megszakadt `SENDING` → `PENDING` |

A szállítmánynak nincs saját tárolt állapota, az avizóiból következik **[J]**. Csomag: `EXPECTED` → `ARRIVED` a kolli beolvasásakor; téves beolvasás visszavonható, amíg nincs készletre vett tétele **[J]**.

## 5. Adatigény

**[J]** Minden tulajdonoshoz kötött entitásnál kötelező a tulajdonos, és összetett idegen kulcs védi **[K]**. A csatorna, a bejövő fájl, a szállítmány, a számla és a csomag több tulajdonosé is lehet, ezért nincs tulajdonosa; a csak saját tulajdonost látó felhasználó ezeket kizárólag a saját avizóján át, a többi tulajdonos adatai nélkül látja.

| Entitás | Kötelező adatok | Egyediség és szabály |
|---|---|---|
| Csatorna | engedélyezett tulajdonosok, irány, típus, elérés, mappa, fájlnévminta, teljességi módszer, aktív; bejövőnél oszlopleképezés és elválasztó | A titok a `config/local.php`-ban, itt csak a kulcsneve. SFTP-nél kiszolgálókulcs, FTPS-nél tanúsítvány-ellenőrzés kötelező **[K]** |
| Bejövő fájl | csatorna, eredeti név, tárolt név, méret, SHA-256, állapot, próbálkozások száma, időpontok; sikernél a szállítmány | SHA-256 |
| Fájlhiba | fájl, próbálkozás, kód, üzenet; sor, mező, kapott érték, ahol értelmezett | Csak bővíthető |
| Szállítmány | eredet (`FILE`, `MANUAL`), várható nap, ha ismert; fájlból a bejövő fájl | Bejövő fájlonként egy |
| Avizó | szállítmány, tulajdonos, állapot; lezáráskor vagy visszavonáskor felhasználó, időpont, megjegyzés | Szállítmány + tulajdonos |
| Beszállítói számla | szállítmány, feladó, számlaszám | Feladó + számlaszám |
| Csomag | szállítmány, számla, csomagazonosító, állapot; átvevő és időpont | Szállítmány + csomagazonosító |
| Avizótétel | avizó, csomag, tulajdonos, cikk, eredet (`ADVISED`, `UNADVISED`), várt, átvett, ebből sérült és visszatartott mennyiség, leltárra váró különbség | Csomag + cikk. Mennyiség nem negatív; sérült + visszatartott ≤ átvett. Csomag nélkül talált áruhoz a jogosult gyűjtőcsomagot vesz fel |
| Átvétel | tétel, tulajdonos, cikk, készletművelet, hely, mennyiség, készletállapot, állapot, felhasználó, időpont; javításnál indok, visszakönyvelő művelet, helyettesítő átvétel | A készletművelet egyedi |
| Ismeretlen áru jelzése | tulajdonos, avizó, leírás, mennyiség, jelző, állapot | – |
| Outbox sor | tulajdonos, csatorna, típus, hivatkozás, fájlnév, tartalom, állapot, próbálkozások, következő időpont, utolsó hiba | Típus + hivatkozás |

**Következmények a meglévő sémára és kódra:**

- A leltárkérés új oka a `RECEIPT_ERROR`, hivatkozással az átvételre. Az okot ma `CHECK` korlátozza, ezért új migráció kell.
- A `REVERSAL` sémája megfelel: teljes mennyiséget és egyszeri visszakönyvelést enged. A `StockMovementService` új művelete a javítás, amelynek eredménye két készletműveletet is megnevezhet.
- A `StockMovementService` ma nem kapja meg az `InboundGateway`-t, csak a kivezetés ellenőrzése; a függőség bővül.
- Az `AuditLog::record()` ma felhasználót és `request_id`-t feltételező hívásokra készült; a CLI-folyamathoz felhasználó nélküli változat kell.
- Új jogosultságok, szerepkör-hozzárendelések és táblaszintű jogok migrációval és a `02_app_grants.sql` bővítésével.

**Egyeztethetőség.** Teszt ellenőrzi, hogy minden tételnél az átvett mennyiség egyenlő a `VALID` és `COUNT_REQUESTED` átvételek összegével, és hogy ez megegyezik a tételre hivatkozó mozgások előjeles összegével. A `REVERSAL` is a tételre hivatkozik.

## 6. Kivételek kezelése

A 3. szakaszban részletezett esetek itt nem ismétlődnek. **[J]**

| Eset | Kezelés |
|---|---|
| Félig feltöltött fájl | Nem töltődik le, a következő futás újra megnézi |
| Távoli kiszolgáló nem elérhető, vagy a kulcsa megváltozott | Nincs letöltés, a hiba megjelenik a listán, a többi csatorna feldolgozása folytatódik |
| Zárolási időtúllépés vagy deadlock befogadáskor | Legfeljebb 3 próbálkozás **[K]**, utána a fájl `RECEIVED` marad, a következő futás folytatja; nem számít tartalmi hibának |
| Rossz cikk szkennelése | „A cikk nem szerepel az avizón”, könyvelés nélkül; idegen tulajdonos azonos kódú cikke nem jelenik meg |
| Egy kód az egyik cikk vonalkódja és egy másik cikkszáma | Elutasítás, az admin javítja a törzsadatot (`ITEM_AMBIGUOUS`) |
| `RECEIVING` hely megtelt | A dolgozó a következő részletet másik helyre könyveli; méretet a rendszer nem ismer |
| `COUNTING`, `LOCKED` vagy `INACTIVE` átvételi hely | Elutasítás az ok megnevezésével |
| Hálózati hiba igazoláskor | Az eszköz ugyanazzal a `request_id`-val ismétel |
| Nincs beállított kimenő csatorna lezáráskor | A lezárás sikerül, az outbox sor várakozik, és hibaként látható |
| Képletként értelmezhető szöveg a kimenő CSV-ben | A `=`, `+`, `-`, `@` kezdetű szövegmező aposztrófot kap **[K]**; ezt a tulajdonosnak átadott formátumleírás tartalmazza |

## 7. Elfogadási kritériumok

**Bejövő fájl**

- **AC-39** Adott egy hibátlan fájl két tulajdonos cikkeivel. Amikor feldolgozzák, akkor egy szállítmány és tulajdonosonként egy `ANNOUNCED` avizó jön létre, a fájl az `archive` mappába kerül, és nem jön létre készlet vagy mozgás.
- **AC-40** Adott egy átnevezésre váró vagy még növekvő méretű fájl. Amikor a letöltő fut, akkor a fájlhoz nem nyúl.
- **AC-41** Adott egy `PROCESSED` fájl. Amikor azonos tartalom más néven érkezik, akkor az avizó nem változik, és új fájlrekord sem jön létre.
- **AC-42** Adott egy fájl, amelynek 2. sorában ismeretlen a cikkszám, 3. sorában `10,5` a mennyiség. Amikor feldolgozzák, akkor avizó nem jön létre, a fájl `FAILED`, és mindkét hiba sorral és mezővel látható.
- **AC-43** Adott egy `ITEM_UNKNOWN` hibájú fájl. Amikor a cikket létrehozzák és a fájlt újraindítják, akkor létrejön az avizó, és az előző próbálkozás hibái megmaradnak.
- **AC-44** Adott egy csatorna, amelyen csak T1 és T2 engedélyezett. Amikor T3 cikkét is tartalmazó fájl érkezik rajta, akkor `OWNER_MISMATCH` a hiba, és egyik tulajdonosnál sem jön létre avizó.
- **AC-45** Adott kisbetűs cikkszám a fájlban és nagybetűs a törzsben. Amikor feldolgozzák, akkor a tétel a meglévő cikkhez kötődik.
- **AC-46** Adott egy feldolgozás, amely az avizó véglegesítése után, a fájl áthelyezése előtt megszakad. Amikor a folyamat újraindul, akkor a fájl `archive` helyre kerül, és második avizó nem jön létre.
- **AC-47** Adott egy `warehouse_worker`. Amikor hibás fájlt indítana újra, akkor 403 a válasz.

**Avizó**

- **AC-48** Adott egy rögzített beszállítói számla. Amikor más tartalmú fájl ugyanazt a számlát is tartalmazza, akkor a teljes fájl `INVOICE_DUPLICATE`, és a meglévő avizó változatlan, bármilyen állapotú.
- **AC-49** Adott egy szállítmány `ANNOUNCED` avizókkal. Amikor a `warehouse_manager` indokkal visszavonja, akkor minden avizója `CANCELLED`, és átvétel nem könyvelhető rá; átvett kolli után nem vonható vissza.
- **AC-50** Adott két fájl azonos feladóval és számlaszámmal. Amikor egyszerre dolgozzák fel őket, akkor pontosan egy szállítmány jön létre.
- **AC-51** Adott egy `PHASING_OUT` cikk. Amikor új avizó érkezik rá, akkor a teljes fájl `ITEM_NOT_ACTIVE` hibára fut.
- **AC-52** Adott egy fájl két számlával, ahol az egyik számla két csomagnál, és ugyanaz a cikk mindkét csomagban szerepel. Amikor feldolgozzák, akkor egy szállítmány jön létre két számlával, és a cikknek két külön tétele van.
- **AC-53** Adott egy `PHASING_OUT` cikk készlet nélkül, nyitott avizóval. Amikor `DISCONTINUED` állapotot állítanának be, akkor a kérés elutasítva, és a válasz megnevezi az avizót.
- **AC-54** Adott egy `ACTIVE` cikk. Amikor a befogadás és a `PHASING_OUT` beállítása egyszerre fut, akkor vagy a befogadás véglegesül előbb és az avizó érvényes, vagy a fájl `ITEM_NOT_ACTIVE`; `DISCONTINUED` cikkre nyitott, fájlból származó avizó egyik sorrendben sem marad.

**Átvétel**

- **AC-55** Adott egy átvett kolli 100 darabos tétellel. Amikor 60, majd 40 darabot vesznek készletre két helyre, akkor két `RECEIPT` készül, az átvett mennyiség 100, az avizó `RECEIVING`.
- **AC-56** Adott 100 várt és 90 átvett darab. Amikor 15 darabot könyvelnének megerősítés nélkül, akkor nincs könyvelés, és a válasz közli a várt 100 és az új 105 darabot; megerősítve a 15 darab könyvelődik.
- **AC-57** Adott egy tétel. Amikor 3 darabot sérültként vesznek át, akkor 3 darab `DAMAGED` készlet áll a `RECEIVING` helyen, és a tétel sérült mennyisége 3.
- **AC-58** Adott egy kérés, amely idegen `owner_id` vagy `advised` értéket is tartalmaz. Amikor feldolgozzák, akkor a könyvelés kizárólag az avizótétel adatai szerint történik.
- **AC-59** Adott egy `ACTIVE` állapotban avizált, azóta kifutó cikk. Amikor átveszik, akkor `AVAILABLE`; ugyanez a cikk nem avizált tételként `ON_HOLD`.
- **AC-60** Adott az avizón nem szereplő cikk. Amikor a `warehouse_worker` átvenné vagy tételt venne fel, akkor a kérés elutasítva; a `trouble_shooter` által felvett tételre a dolgozó könyvelhet.
- **AC-61** Adott egy `warehouse_worker` vagy `admin`. Amikor kézi avizót hozna létre, akkor 403 a válasz.
- **AC-62** Adott T1 áruja az R helyen. Amikor T2 avizójára vennének át árut R-re, akkor a kérés elutasítva, és az üzenet T1-et nem nevezi meg.
- **AC-63** Adott 100 várt darab, eddig 0 átvétellel. Amikor két dolgozó egyszerre 60-60 darabot igazol, akkor az egyik könyvelődik, a másik megerősítést kér; megerősítés után az átvett mennyiség 120.
- **AC-64** Adott egy sikeres átvétel. Amikor ugyanaz a `request_id` újra beérkezik, akkor a készlet és az átvett mennyiség nem változik, és a válasz az eredeti.
- **AC-65** Adott egy átvétel, amely a mozgás könyvelése után, az avizó léptetésekor hibára fut. Amikor visszagördül, akkor a készlet, a napló, az átvételi sor és a tétel mennyisége is az eredeti.

**Kolli**

- **AC-82** Adott egy `EXPECTED` kolli. Amikor a dolgozó beolvassa, akkor `ARRIVED`, a szállítmány avizói `RECEIVING` állapotúak, és készlet vagy mozgás nem jön létre.
- **AC-83** Adott egy átvett, 12 soros kolli. Amikor 8 sort készletre vesznek, akkor pontosan 8 `RECEIPT` van, a kolli haladása 8/12, a 8 sor készlete betárolható, a hátralévő 4 sor később is készletre vehető.
- **AC-84** Adott egy `EXPECTED` kolli. Amikor tételt vennének belőle készletre, akkor a kérés elutasítva.
- **AC-85** Adott egy kolli T1 és T2 tételével. Amikor T1 tételét R1-re könyvelik, majd T2 tételét is R1-re könyvelnék, akkor a második elutasítva; R2-re sikerül.
- **AC-86** Adott egy szállítmány T1 egyező és T2 hiányos avizójával. Amikor a dolgozó befejezi, akkor T1 avizója `CLOSED` egy visszajelzéssel, T2 avizója `DISCREPANCY` visszajelzés nélkül.
- **AC-87** Adott egy `owner_user` T1-hez. Amikor közös szállítmányt, kollit vagy fájlhibát kér le, akkor T2 tételei, darabszámai és hibái nem szerepelnek a válaszban.

**Javítás**

- **AC-66** Adott 100 darabos átvétel, R-en 100 darab. Amikor 90-re javítják, akkor R 90, az átvett mennyiség 90, a napló egy +90 `RECEIPT` és egy −100 `REVERSAL` sorral bővül, az eredeti sor változatlan.
- **AC-67** Adott ugyanez az átvétel, de 90 darabot már betároltak. Amikor 90-re javítják, akkor R 0, a standard hely 90 darabja változatlan, az átvett mennyiség 90.
- **AC-68** Adott ugyanez az átvétel, de mind a 100 darabot betárolták. Amikor 90-re javítják, akkor nincs mozgás, leltárkérés jön létre a standard helyre, és a visszajelzésben 90 szerepel.
- **AC-69** Adott egy már javított átvétel. Amikor ugyanazt újra javítanák, akkor a kérés elutasítva.
- **AC-70** Adott a cikkre nyitott „nem fér el” jelzés. Amikor az átvételét javítanák, akkor a kérés elutasítva, új átvétele viszont könyvelhető.

**Lezárás és visszajelzés**

- **AC-71** Adott egyező, `RECEIVING` avizó. Amikor a dolgozó befejezi, akkor `CLOSED`, és pontosan egy outbox sor jön létre.
- **AC-72** Adott hiányos avizó. Amikor a dolgozó befejezi, akkor `DISCREPANCY`, outbox sor nincs, új átvétel nem könyvelhető; a `warehouse_manager` megjegyzéssel lezárhatja, a dolgozó nem.
- **AC-73** Adott egy átvétel és egy befejezés egyszerre. Amikor mindkettő lefut, akkor az átvétel vagy beleszámít az értékelésbe, vagy készlethatás nélkül elutasított.
- **AC-74** Adott egy `CLOSED` avizó. Amikor átvételt, javítást vagy visszavonást kérnének rá, akkor mindegyik elutasítva.
- **AC-75** Adott egy lezárt avizó és elérhetetlen kiszolgáló. Amikor a küldés sikertelen, akkor az avizó `CLOSED` marad, a küldés ismétlődik, a korlát után `FAILED` és a felületen látható.
- **AC-76** Adott egy `owner_user`. Amikor idegen tulajdonos avizóját vagy fájlhibáját kéri le, akkor 404 a válasz.
- **AC-77** Adott az itt leírt műveletek tetszőleges sorozata. Amikor lefut, akkor teljesül az AC-36, és minden tételnél az 5. szakasz egyeztetése.

## 8. Döntések és nyitott kérdések

### Eldöntve, 2026-12-24 **[K]**

| # | Kérdés | Döntés |
|---|---|---|
| b | Ismeretlen cikkszám | A teljes fájl megáll, a beszerzők létrehozzák a cikket. Az új cikk a `NEW_PART` zónán át kap helyet |
| c | Többlet | Megerősítés után átvehető |
| d | Avizó nélküli áru | A `trouble_shooter` vagy a `warehouse_manager` engedélyezi |
| e | Visszajelzés | Egyszer, lezáráskor, SFTP-n |
| f | Lezárás | Normál esetben a dolgozó, eltérésnél a `trouble_shooter` vagy a `warehouse_manager` |
| g | Módosítás | Nincs módosító fájl; egy beszállítói számla csak egyszer kerülhet be |
| h | Téves átvétel javítása | `warehouse_manager` vagy `trouble_shooter`, indokkal |
| i | `NEW_PART` zóna | Minden cikk ide kerül, amelynek nincs standard tárhelye |
| j | Méretek | A cikknél tároljuk; a helyet a `trouble_shooter` választja |
| k | Beszerzők | `purchaser` a hozzárendelt tulajdonosokra, több a többhöz kapcsolattal; `purchasing_manager` minden tulajdonosra |
| l | Több tulajdonos egy kamionon | Lehet, egy fájlban is; a tulajdonost a cikkszám azonosítója jelöli |
| m | Csomagonkénti átvétel | A kolli átvétele és a tételek készletre vétele külön lépés |
| n | Számla és kamion | Egy számla egy kamionon érkezik, egy kamionon több számla lehet; a feladónál maradt kollit az alkalmazás nem kezeli külön |

### Nyitott

A javaslat érvényes, amíg nincs döntés.

| # | Kérdés | Javaslat |
|---|---|---|
| a | A fájl pontos mezői, kódolása; hol és hogyan szerepel a tulajdonos a cikkszámban; van-e a kamionnak azonosítója; egyedi és vonalkódos-e a csomagazonosító | A mintafájl alapján dől el |

### Nem kért ötletek

Ezek nem részei a hatókörnek:

- hibajelentő fájl küldése a tulajdonosnak a sikertelenül feldolgozott avizóról;
- figyelmeztetés a várható napon túl nyitva maradt avizókra;
- fénykép csatolása a sérült áruhoz.
