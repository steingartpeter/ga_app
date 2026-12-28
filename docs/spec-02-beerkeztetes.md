# Specifikáció 02 – Beérkeztetés

Jelölések a `spec-01` szerint: **[K]** a megrendelő döntése vagy a `CLAUDE.md` előírása, **[F]** feltételezés, **[J]** javaslat. A szakasz vagy táblázat elején álló jelölés az eltérően nem jelölt részekre is érvényes. A **[J, 8a]** alakú jelölés a 8. szakasz még megválaszolatlan kérdésére utal.

## 1. Cél és hatókör

**Cél:** a tulajdonos előzetes adata (avizó) és a ténylegesen átvett áru összevetése úgy, hogy készletet csak a kolliból való betárolás hozzon létre, és minden eltérés látható, lezárt és visszajelzett legyen.

**Hatókörben:** bejövő fájl, avizó, kollik átvétele az átvételi zónába, betárolás a kolliból, könyvelés javítása, lezárás, visszajelzés a tulajdonosnak.

**Hatókörön kívül, csak csatlakozási pontként:**

| Téma | Csatlakozási pont |
|---|---|
| Áthelyezés, új cikk helye | A kolliból a készlet közvetlenül a célhelyre kerül. A „nem fér el” jelzés rendezését a `spec-01` 3.3, az új cikk útját a 3.8 írja le. |
| Sérült áru elkülönítése | `DAMAGED` és `ON_HOLD` áru a kolliból közvetlenül `BLOCKED` helyre kerül (`spec-01` 3.7). |
| Cikk kivezetése | A modul válaszol arra, van-e nyitott avizó a cikkre (3.6). |
| Leltár | Leltárkérés, ha a téves átvétel már nem könyvelhető vissza (3.7). Az éves leltár előtt nem maradhat folyamatban lévő átvétel (4.2). |
| Rendelésfájl, HU-adatfájl | Ugyanezt a csatornát, fájlnyilvántartást és outboxot használhatja; a tartalmukat saját specifikáció írja le. |
| Riportok | Az avizó, az átvétel és az interfészhibák olvasása. |

## 2. Szereplők és jogosultságok

A jogosultságok nevei **[J]**. A `receipt.confirm` már létezik, a többi új.

| Művelet | Jogosultság | Szerepkör | Forrás |
|---|---|---|---|
| Kolli átvétele, betárolás a kolliból, „kolli kész”, ismeretlen áru jelzése, átvétel befejezése | `receipt.confirm` | `warehouse_worker`, `trouble_shooter`, `warehouse_manager`, `admin` | K |
| Avizó nélküli áru engedélyezése: kézi avizó, nem avizált cikk felvétele | `inbound.authorize` | `trouble_shooter`, `warehouse_manager` | K |
| Eltérés lezárása, visszaadás átvételre, téves átvétel javítása, avizó visszavonása | `inbound.resolve` | `trouble_shooter`, `warehouse_manager` | K; a visszavonás J |
| Csatorna beállítása, hibás fájl újraindítása vagy elvetése, sikertelen küldés újraindítása | `interface.manage` | `admin` | J |
| Avizók és fájlhibák olvasása, minden tulajdonosra | `stock.view_all` | A raktári szerepkörök, `admin`, `auditor`, `purchasing_manager` | J |
| Tételérték olvasása, a látható tulajdonosokra | `inbound.view_value` | `purchaser`, `purchasing_manager`, `admin` | A külön jog K, a szerepkörök J |
| Avizók és fájlhibák olvasása, saját tulajdonosra | `stock.view` | `owner_user`, `purchaser` | J |

A fájlfeldolgozás és a küldés felhasználó nélküli CLI-folyamat. Naplósorában a felhasználó üres, ezt az `audit_log` engedi. **[J]**

## 3. Folyamat

### 3.1 Bejövő fájl

Eszköz és szereplő: ütemezett CLI-folyamat, zárral védve a párhuzamos futás ellen **[K]**. Készlethatás egyik lépésben sincs **[K]**.

| # | Lépés | Szabály |
|---|---|---|
| 1 | Csatorna kiválasztása | A csatorna egy vagy több engedélyezett tulajdonoshoz tartozik **[J]**. A tulajdonost a kollifejléc beszállító-azonosítója adja **[K]**; a csatorna beállítása mondja meg, melyik azonosító melyik tulajdonosé **[J]**. Típus: SFTP, FTP(S) vagy helyi mappa. |
| 2 | Teljesség ellenőrzése | Csatornánként egy módszer. **Átnevezés:** csak a megadott mintára illeszkedő név kész, például `*.csv`, de nem `*.tmp`. **Stabil méret:** két egymást követő futásnál azonos méret és módosítási idő **[J]**. |
| 3 | Letöltés | Helyi, generált névvel az `inbound` mappába. Az eredeti név csak adatként tárolódik, útvonalban nem szerepel **[K]**. |
| 4 | SHA-256 és nyilvántartásba vétel | Lásd a duplikáció táblázatát. |
| 5 | Távoli fájl eltávolítása | Csak a helyi nyilvántartásba vétel után: törlés vagy áthelyezés a távoli archívumba, csatornánként beállítva **[J]**. Sikertelen eltávolításnál a következő futás csak az eltávolítást ismétli, amíg a fájl mérete és módosítási ideje változatlan; a felülírt fájl új beküldésnek számít. Méret vagy módosítási idő nélkül a fájl nem fogadható **[J]**. |
| 6 | Feldolgozás | `inbound` → `processing`, értelmezés, majd validálás és avizó írása egyetlen tranzakcióban. |
| 7 | Lezárás | Siker: `archive`. Hiba: teljes visszagörgetés, majd külön tranzakcióban a hibák rögzítése, a fájl az `error` mappába kerül. |

**Megszakadás [J].** Az avizó és a fájl `PROCESSED` állapota együtt véglegesül, ezért az adatbázis az irányadó, a mappa csak követi. Újrainduláskor a `PROCESSING` állapotban maradt fájl elölről feldolgozható; a már `PROCESSED` fájlnál csak az áthelyezés pótlandó. Öt megszakadt próbálkozás után a fájl `FAILED`, `PROCESSING_INTERRUPTED` hibával; újraindítva új keretet kap. A zárolási ütközés nem számít próbálkozásnak.

**Korlátok [J].** Csatornánként és futásonként legfeljebb 200 fájl és 300 másodperc, a távoli listából legfeljebb 1 MB. A maradék a következő futásban jön, a korlát elérése naplózott.

**Duplikációvédelem.** A két szint **[K]**, a részletek **[J]**.

| Mi érkezik | Eredmény |
|---|---|
| Azonos lenyomat, az eredeti `PROCESSED` | Nem dolgozza fel, a beérkezés naplózva |
| Azonos lenyomat, az eredeti `FAILED` vagy `REJECTED` | Az eredeti rekord újraindul, új rekord nem jön létre |
| Azonos lenyomat, az eredeti `RECEIVED` vagy `PROCESSING` | Nincs teendő |
| Más lenyomat, de legalább egy számlája vagy szállítmányazonosítója az adott tulajdonosnál már szerepel | A teljes fájl `FAILED`, `INVOICE_DUPLICATE` vagy `SHIPMENT_DUPLICATE`; a meglévő avizó változatlan **[K]** |

### 3.2 Formátum és validálás

**Szerkezet [K].** Kolli lista. Egy fájlban több szállítmány (kamion) is lehet, ezeket a szállítmányazonosító választja szét. Bármelyik hibája a teljes fájlt megállítja. A formátum pontosvesszővel tagolt CSV, fejlécsor nélkül, CRLF sorvéggel; minden sort pontosvessző zár. A mintafájl ASCII kódolású; az UTF-8 is elfogadott **[J]**.

| # | Kollifejléc („C”) | Kollitétel („D”) |
|---|---|---|
| 1 | Beszállító azonosítója, ez adja a tulajdonost | A vevő (mi) azonosítója a beszállítónál |
| 2 | Proforma számla száma és közvetlenül utána a szállítás kezdőnapja (`ÉÉÉÉHHNN`), elválasztó nélkül | Számla száma |
| 3 | A vevő (mi) azonosítója a beszállítónál | Cikkszám |
| 4 | Szállítmány azonosítója | Megnevezés |
| 5 | Szállító cég neve | Darabszám |
| 6 | Jármű rendszáma | Tétel összértéke és pénzneme egybeírva, például `620EUR` |
| 7 | Kolli azonosítója | Beszerzési dokumentum azonosítója |
| 8 | Kolli típusa | Beszerzési dokumentum tétele |
| 9 | `C` és a kolli sorszáma, például `C001` | Kolli azonosítója |
| 10 | – | `D` és a kolli sorszáma, például `D001` |

Kitalált mintafájl:

```csv
10001;900120300115;20001;500001;MINTA FUVAR;ABC123;70001;DOBOZ;C001;
20001;9001;DEMO100;MINTA LÖKHÁRÍTÓ;4;620EUR;4500000001;000010;70001;D001;
20001;9001;DEMO100;MINTA LÖKHÁRÍTÓ;3;465.50EUR;4500000002;000020;70001;D001;
```

Ellenőrzések **[J]**, ahol más jelölés nincs:

| Adat | Szabály |
|---|---|
| Sortípus | A záró jelölés első betűje; a mezők száma a típusnak megfelelő |
| Beszállító azonosítója | A csatornán beállított azonosító **[K]**. Egy kolli egy tulajdonosé **[K]** |
| Vevő azonosítója | Ha a csatornán be van állítva, egyeznie kell vele, a fejlécben és a tételben is |
| Számla | A fejléc utolsó 8 számjegye érvényes dátum, az előtte álló rész egyezik a kolli tételeinek számlaszámával |
| Szállítmány | Azonos szállítmányazonosítónál a szállító, a rendszám és a kezdőnap is azonos |
| Kolli azonosítója | A fájlban egyedi. A tétel a saját kollija fejléce után áll, azonos azonosítóval és sorszámmal |
| Cikkszám | Nagybetűsre alakul **[K]**; egy kolliban többször is szerepelhet, más beszerzési tétellel **[K]** |
| Beszerzési dokumentum és tétel | Együtt a kollin belül egyedi; szövegként tárolódik, a vezető nullákkal |
| Darabszám | Csak számjegyek, 1 és 2 147 483 647 között; `10,0` és `1e3` hibás |
| Érték | Nem negatív szám, legfeljebb két tizedessel, pont vagy vessző tizedesjellel; utána háromjegyű pénznem. Ezres tagolás hibás |

Tétel nélküli kollifejléc és fejléc nélküli kollitétel szerkezeti hiba.

**Hibakezelés [J].** A validálás nem áll meg az első hibánál. Minden hiba tartalmazza a sor számát, a mezőt, a kapott értéket, a hibakódot és a magyar üzenetet. Szerkezeti hibánál (kódolás, hiányzó oszlop, üres fájl, méretkorlát) csak fájlszintű hiba készül. Az összeg és pénznem alakú kapott érték nem kerül a hibalistába, mert a tételérték külön joggal olvasható. Az üzenet más beszállító adatát és sorszámát nem idézi. A fájlméret és a sorok száma korlátozott, alapértelmezés 5 MB és 2000 sor, mert az elfogadás minden érintett cikket zárol.

| Üzleti hiba | Kód | Jellemző javítás |
|---|---|---|
| Ismeretlen cikkszám; a teljes fájl hibára fut **[K]** | `ITEM_UNKNOWN` | A beszerző létrehozza a cikket, utána a fájl újraindítható. A cikk további útja: `NEW_PART` zóna (`dontesek.md`) |
| Kifutó vagy kivezetett cikk **[K]** | `ITEM_NOT_ACTIVE` | A küldő új fájlt ad, vagy a jogosult visszaállítja a cikket |
| Ismeretlen beszállító-azonosító, vagy eltérő vevőazonosító | `OWNER_MISMATCH`, `CUSTOMER_MISMATCH` | Hibás vagy rossz csatornára küldött fájl, elvetés |
| Már rögzített beszállítói számla vagy szállítmány **[K]** | `INVOICE_DUPLICATE`, `SHIPMENT_DUPLICATE` | A fájl elvetése; a szükséges módosítás a rendszeren kívül egyeztetve, lásd 3.3 |

**Felületi lista.** Csatorna, érintett tulajdonosok, fájlnév, érkezés, állapot, próbálkozások száma és a legutóbbi hibák. Az admin a `FAILED` fájlt újraindíthatja vagy indokkal elvetheti. A fájl tartalma a felületen nem szerkeszthető: hibás adatnál a küldő ad új fájlt **[J]**. A korábbi próbálkozások hibái megmaradnak. A csak saját tulajdonost látó felhasználó a közös fájlból kizárólag a saját tulajdonosának soraira vonatkozó hibákat látja; a nem azonosítható sorok hibáit csak a `stock.view_all` joggal rendelkezők **[J]**.

### 3.3 Avizó létrehozása és módosítása

- Egy fájl szállítmányonként **[K]**, azon belül tulajdonosonként egy avizót hoz létre `ANNOUNCED` állapotban **[J]**. A szállítmány közös lehet; a számla, a kolli és a tétel mindig egy tulajdonos avizójához tartozik. Így az elkülönítés, a lezárás és a visszajelzés tulajdonosonként működik.
- Egy beszállítói számla és egy szállítmányazonosító tulajdonosonként csak egyszer kerülhet be **[K]**. Egyedi kulcs is védi, így két egyszerre feldolgozott fájl közül is csak az egyik sikerül.
- **Módosító és törlő fájl nincs [K].** A módosítást a felek más csatornán intézik; kevés ilyen eset várható.
- A rendszerben a módosítás az átvételkor eltérésként jelenik meg. A tévesen küldött, még meg nem kezdett szállítmányt a jogosult indokkal visszavonhatja; minden avizója `CANCELLED` lesz **[J]**. A visszavont szállítmány számlája foglalt marad, az árut kézi avizóval lehet átvenni az eredeti szállítmányra hivatkozva **[J]**. Ilyenkor a számla nem adható meg újra; a visszajelzésben az eredeti számla szerepel, ha pontosan egy volt.
- **Feladónál maradt kolli.** Ritka anomália, az alkalmazás nem kezeli külön **[K]**: a kolli a befejezéskor hiányként jelenik meg, és más fájlban nem szerepel újra.

### 3.4 Tényleges átvétel

**Eszköz:** mobil felület vonalkódolvasóval. A folyamat **[K, 2026-12-27]**, a részletek **[J]**:

| # | Lépés | Szkennelés | Hatás |
|---|---|---|---|
| 1 | **Kolli átvétele** a targoncás lerakodáskor | Szállítmány kiválasztása → átvételi zóna → kolliazonosító | A kolli `ARRIVED`, a zóna rögzül. Készlethatás nincs. Az első átvett kolli a szállítmány minden avizóját `RECEIVING` állapotba viszi |
| 2 | A kolli a polcok közé kerül | Nincs | A rendszer nem követi |
| 3 | **Betárolás a kolliból**, cikkenként | Kolli → cikk → darabszám → célhely | Önálló `RECEIPT` és tranzakció: a készlet a célhelyen jön létre |
| 4 | **Kolli kész** | Gomb, az eltérések összegzése után | A kolli `DONE`; a hiány és a többlet a tételeken látszik |

- **Átvételi zóna:** `RECEIVING` típusú, `ACTIVE` hely. Bármennyi kolli állhat benne, bármelyik tulajdonosé. A zónát egyszer kell beolvasni, utána több kolli is következhet. Alkatrész a zónába nem könyvelhető.
- **Feltételezés:** a rendszer a lerakott kolli tartalmát az okmányok szerintinek tekinti, amíg ki nem pakolják. A tényleges tartalom a 3. lépésben derül ki.
- **Célhely:** a `spec-01` 3.2 táblázata szerint a cikk standard helye, új cikknél `NEW_PART`, sérült vagy visszatartott árunál `BLOCKED` hely.
- Egy kollit több dolgozó, több részletben is kipakolhat. A felület kollinként mutatja a haladást, például „12 sorból 8 betárolva, 4 hátravan” **[K]**. Ez számított adat.
- Készletre könyvelni csak `ARRIVED` kolliból lehet, a kolli kiválasztásához a kollit be kell olvasni. Ha ugyanaz a kolliazonosító több szállítmányban is kipakolásra vár, a dolgozó választ.
- A tulajdonost a kolli adja, nem a cikk vonalkódja.
- **Kolli kész:** a felület előtte cikkenként kiírja a várt és a betárolt darabszámot. Eltérésnél a felület megerősítést kér. Nem zárható le, amíg a kollihoz nyitott „nem fér el” jelzés vagy abból indult áthelyezés tartozik. Üres kolli is készre jelenthető, ekkor minden tétele hiány.
- **Folytatás:** amíg az avizó `RECEIVING`, a kész kolli megerősítéssel újra megnyitható, ha mégis maradt benne áru. Kész kollira új tétel is csak újranyitás után vehető fel **[J]**.
- **Beérkezett, betárolásra vár [K]:** külön kimutatás a `ARRIVED` kollik hátralévő mennyiségéről, tulajdonosonként és cikkenként, „az okmány szerint” megjelöléssel. Tételenként a várt és a már betárolt mennyiség különbsége, legalább nulla. Nem készlet, és nem foglalható.
- **Többször szereplő cikk [K]:** ha egy cikk a kolliban több beszerzési tétellel szerepel, a dolgozó az összesített várt darabszámot látja, és egyszer igazol. A rendszer a darabokat a fájl sorrendjében osztja szét a tételek között; a hiány az utolsó tételeken, a többlet a legutolsón jelenik meg. Példa: 4+3+4+4+3+4 várt darabból 20 megvan, ekkor az utolsó tételen 2 darab a hiány.
- **Tételérték [K]:** tárolódik, de csak `inbound.view_value` joggal olvasható. A raktári képernyőkön nem jelenik meg.

| Eset | Rendszerválasz | Készlethatás |
|---|---|---|
| Várt áru, teljes vagy részmennyiség | Könyvelés, a képernyő mutatja a várt és az eddig betárolt mennyiséget | `RECEIPT`: célhely +n `AVAILABLE`, foglalás nincs |
| Egy cikk több részletben | Minden részlet külön könyvelés | Részletenként egy `RECEIPT` |
| Többlet **[K]** | Megerősítést kér, a várt és az új összes mennyiség kiírásával; megerősítve a tényleges mennyiség könyvelődik | `RECEIPT` a teljes tényleges mennyiséggel |
| Nem fér el a standard helyen **[K]** | Ami elfér, könyvelhető; a többi a kolliban marad, és jelzést kap (`spec-01` 3.3) | Csak a betárolt részre |
| Hiányzó kolli | A befejezéskor `EXPECTED` állapotban maradt, minden tétele hiány | Nincs |
| A listán nem szereplő kolli | A jogosult felveszi a szállítmányhoz, a tételei nem avizáltak | Felvétel: nincs; betárolás: `RECEIPT` |
| Hiány | Betároláskor nincs teendő, a „kolli kész” lépésnél derül ki | Nincs |
| Sérült áru **[K]** | Külön könyvelés „sérült” állapottal, zárolt helyre | `RECEIPT`: `BLOCKED` hely +n `DAMAGED` |
| Ismert, de az avizón nem szereplő cikk | Elutasítás; `inbound.authorize` joggal nem avizált tétel vehető fel, utána átvehető | A tétel felvétele: nincs; a betárolás: `RECEIPT` |
| Ismeretlen cikk | A dolgozó jelzést ad (leírás, darabszám), az áru elkülönítve vár. A beszerző létrehozza a cikket, a jogosult felveszi a tételt, ezután betárolható | Nincs, amíg a cikk nem létezik |
| Avizó nélküli szállítmány **[K]** | Jogosult kézi avizót hoz létre a tulajdonos, a csomagok és a tételek megadásával. A felület előbb felsorolja a hibás fájlokat | Létrehozás: nincs; betárolás: `RECEIPT` |
| Kifutó cikk, a korábban befogadott avizón szerepel **[K]** | Szabályos betárolás | `RECEIPT`: +n `AVAILABLE` |
| Kifutó cikk nem avizált tételként, vagy kivezetett cikk | A rendszer kiírja, hogy az áru visszatartott, és zárolt helyet kér | `RECEIPT`: `BLOCKED` hely +n `ON_HOLD` |
| Más tulajdonos által használt, nem megfelelő típusú vagy állapotú hely | Elutasítás a `spec-01` 6. szakasza szerint | Nincs |

- Nem avizált tétel várt mennyisége 0, ezért minden darabja eltérésként jelenik meg. Többlet-megerősítés nem kell hozzá, mert a felvétele már engedélyezés volt.
- A csomagazonosító a szállítmányon belül egyedi, több tulajdonos esetén is.
- Ha a szállítmány tulajdonosa nem állapítható meg, az áru nem vehető fel a rendszerbe, amíg a raktárvezető nem tisztázza **[J]**.
- `NEW_PART` és `BLOCKED` helyen egyszerre csak egy cikkszám állhat **[K]** (`spec-01` 4.1). A már ott álló áru cikkét a hibaüzenet megnevezi, más tulajdonosét nem.
- Megszakításkor csak az igazolt részletek könyveltek; a kolli `ARRIVED` marad, más dolgozó folytathatja.
- Nyitott „nem fér el” jelzés vagy teljes áthelyezés mellett a cikk ép darabjai a kolliban várnak. Ez a cikk más kollikban lévő darabjaira is igaz. A kolli többi cikke közben betárolható.

### 3.5 Befejezés és lezárás

A lezárás szereplői **[K]**, a részletek **[J]**. A dolgozó a szállítmányra adott „Átvétel kész” művelettel jelzi, hogy több áru nem várható. Feltétele, hogy minden átvett kolli `DONE` legyen **[K]**; a felület az utolsó kolli után felkínálja. A rendszer ezután minden tulajdonos avizóját külön értékeli: az egyik lezárulhat akkor is, ha a másik eltérésre vár. A felület előtte kiírja a hiányzó (`EXPECTED`) kollikat és az eltérő tételeket; ezeket a befejezés jelöli hiányként. Készlethatás nincs. **Egyezés**, ha mind teljesül:

- minden avizált tétel betárolt mennyisége egyenlő a várttal, és minden darab `AVAILABLE`;
- nincs nem avizált tétel, akkor sem, ha még semmit nem könyveltek rá, vagy az átvételét nullára javították;
- minden kolli `DONE`;
- nincs olyan kolli, amelyből semmit nem tároltak be;
- nincs nyitott ismeretlenáru-jelzés és leltárra váró javítás.

| Helyzet | Eredmény |
|---|---|
| Egyezés | `CLOSED`, és ugyanabban a tranzakcióban létrejön a visszajelzés outbox sora |
| Eltérés | `DISCREPANCY`: új átvétel nem könyvelhető, az avizó megjelenik az eltérések listáján |
| Jogosult lezárja az eltérést | `CLOSED`, kötelező megjegyzéssel, visszajelzéssel. Nyitott ismeretlenáru-jelzés mellett nem zárható le. A megjegyzést csak a minden tulajdonost látó felhasználó olvashatja, mert más tulajdonost is megnevezhet |
| Mégis érkezik vagy előkerül áru | A jogosult visszaadja `RECEIVING` állapotba; az érintett kolli ezután újra megnyitható |
| A szállítmány egyáltalán nem érkezett meg | A jogosult `ANNOUNCED` állapotból teljes hiánnyal zárja le |

A `CLOSED` végleges. A később érkező árura kézi avizó készül, a később észlelt eltérés a leltár feladata.

### 3.6 Csatlakozás a készletmodulhoz

**Jelenlegi helyzet.** A `StockMovementService::receive()` paraméterként kapja az `$ownerId`, `$itemId` és `$advised` értéket, és saját tranzakciót nyit. A `TransactionManager` az egymásba ágyazást elutasítja, ezért a beérkeztetési modul nem foghatja közre a hívást, két külön tranzakció pedig sértené a `CLAUDE.md` 2. integritási szabályát.

**Csatlakozási pont [J]:** az `InboundGateway` bővítése az `OrderGateway::reserved()` mintájára. A gateway a készletművelet nyitott tranzakciójában fut, saját tranzakciót nem nyit, és a kivétele mindent visszagörget.

| Gateway-művelet | Mikor hívja a készletmodul | Feladata |
|---|---|---|
| `hasOpenNotice` (létezik) | Kivezetés és felbontás, a cikk zárolása után | Van-e `ANNOUNCED`, `RECEIVING` vagy `DISCREPANCY` avizó a cikkre, az átvett mennyiségtől függetlenül |
| Kolli feloldása | A könyvelés elején, zárolás nélkül | A kolli azonosítójából megadja a tulajdonost |
| Tételek zárolása és ellenőrzése | A cikk és a tulajdonos zárolása után, könyvelés előtt | Zárolja az avizót, a kollit és a cikk összes tételét a kolliban, ellenőrzi az állapotot és a többlet megerősítését, ellenőrzi, hogy a kolli `ARRIVED`; visszaadja az `advised` értékét |
| Átvétel rögzítése | A `RECEIPT` könyvelése után | Létrehozza az átvételi sort, szétosztja a mennyiséget a tételek között, és lépteti a tételek mennyiségeit |
| Javítás ellenőrzése és rögzítése | A 3.7 művelete közben | Ugyanez a javításra |

**A `receive()` bemenete.** A kérésből csak a kolli azonosítója, a szkennelt cikkkód, a szkennelt célhely, a darabszám, az állapot, a többlet megerősítése és a `request_id` jön. A tulajdonost a szerver a kolliból, az `advised` értéket a tételekből olvassa. A szkennelt cikkkódot a modul a kolli tételeinek cikkei között oldja fel. Egy cikk a kolliban vagy csak avizált, vagy csak nem avizált tétellel szerepelhet. A célhely megengedett típusa a cikk összerendeléséből és a könyvelendő állapotból következik (`spec-01` 3.2), és a zárolások után dől el. Standard helyre könyvelve a cikknek nem lehet nyitott jelzése vagy teljes áthelyezése.

- `advised` = igaz, ha a tétel eredete `ADVISED`, vagyis `ACTIVE` cikkre befogadott fájlból származik. `UNADVISED` tételnél hamis, akkor is, ha a cikk éppen `ACTIVE`.
- Az eredet a befogadáskor rögzül, a cikk későbbi állapotváltása nem módosítja.
- Avizált tétel többlete is avizáltnak számít **[J]**.
- A kérés lenyomatába a kolli, a cikk és a többlet megerősítése is beletartozik. A mozgás hivatkozása a kolli (`INBOUND_PACKAGE`); a tételekre bontást az elosztás tárolja.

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
| A valós mennyiség nagyobb | Kiegészítő könyvelés a különbségre, javítás nem kell; a kész kolli előbb újra megnyitandó |
| A valós mennyiség kisebb (n helyett m) | Mennyiség javítása, lásd lent |
| Rossz cikk, állapot vagy kolli | Javítás m = 0 értékre, majd új, szabályos könyvelés |

**Könyvelés egy tranzakcióban, ebben a sorrendben:** `RECEIPT` +m, majd `REVERSAL` −n az eredeti átvételre hivatkozva, ugyanazon a helyen és készletállapottal. Ha m = 0, csak a `REVERSAL` készül el.

- A sorrend lényeges. A séma csak teljes mennyiségű visszakönyvelést enged, ezért fordított sorrendben a már részben elvitt vagy foglalt áru könyvelése nem lenne javítható. Így elég, ha a helyen a különbség (n − m) szabad mennyiségként megvan.
- Az új átvétel az eredeti készletállapotot kapja, a cikk állapotából nem számolódik újra.
- Egy átvétel egyszer könyvelhető vissza. A javítás új, érvényes átvételt hoz létre, amely ismét javítható.
- Nyitott „nem fér el” jelzés vagy teljes áthelyezés alatt a javítás elutasítva, mert a cikk ilyenkor nem mozgatható.

**Példa:** 100 darabot könyveltek, a valós mennyiség 90.

| Helyzet az L standard helyen | L előtte | Könyvelés | L utána | Betárolt mennyiség |
|---|---|---|---|---|
| Semmit nem foglaltak | 100 / 0 | +90, −100 | 90 / 0 | 90 |
| 85 darab foglalt | 100 / 85 | +90, −100 | 90 / 85 | 90 |
| 95 darab foglalt, csak 5 szabad | 100 / 95 | Nincs, leltárkérés | 100 / 95 | Könyvelt 100, jelentett 90 |

**Ha a különbség nincs meg szabadon a könyvelés helyén** (foglalt, kiszedték vagy áthelyezték), visszakönyvelés nem lehetséges. A jogosult megadja azt a helyet, ahová a téves mennyiség került; alapértelmezés a cikk standard helye. Sérült vagy visszatartott árunál a helyet kötelező megadni. A rendszer leltárkérést hoz létre oda `RECEIPT_ERROR` okkal, és az átvételi soron rögzíti a leltárra váró különbséget. A készletet később a leltár `COUNT_ADJUST` mozgása javítja. A visszajelzésben már a javított mennyiség szerepel. A leltármodul elkészültéig a kérés nyitva marad.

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
- Egy avizóról egy visszajelzés készül, állandó fájlnévvel. Küldés ideiglenes néven, majd átnevezéssel **[K]**. A fájlnév: `receipt-<avizó>-<lezárás UTC ideje>.csv`.
- Ha a küldés sikerült, de a nyugtázás előtt megszakadt a folyamat, a fájl ugyanazon a néven megismétlődhet. A tulajdonosnak ezt a fájlnév alapján egyszer kell feldolgoznia.
- Sikertelen küldés növekvő várakozással ismétlődik, a korlát után `FAILED`, és megjelenik az interfészhibák között. Alapbeállítás: 60 másodpercről kétszereződik, legfeljebb 6 óráig, 10 próbálkozással. Aktív csatorna hiányában a sor vár, új csatorna felvétele után azon megy ki. A lezárást és a készletet nem érinti.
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
| `RECEIVING` → `ANNOUNCED` | A szállítmány egyetlen átvett kollijának visszavonása, lásd 4.3 |
| `ANNOUNCED` → `CANCELLED` | Visszavonás `inbound.resolve` joggal, indokkal |
| `ANNOUNCED` → `CLOSED` | Meg nem érkezett szállítmány, `inbound.resolve` joggal |
| `RECEIVING` → `CLOSED` | „Átvétel kész”, minden átvett kolli `DONE`, egyezés |
| `RECEIVING` → `DISCREPANCY` | „Átvétel kész”, minden átvett kolli `DONE`, eltérés |
| `DISCREPANCY` → `RECEIVING` | Visszaadás átvételre |
| `DISCREPANCY` → `CLOSED` | Az eltérés lezárása |
| `RECEIVING` → `CANCELLED` | Csak kézi avizó, ha minden átvételét 0-ra javították, és nincs nyitott „nem fér el” jelzése |

Nyitott: `ANNOUNCED`, `RECEIVING`, `DISCREPANCY`. **Éves leltár előtt [K]** minden mozgást le kell zárni: nem maradhat `RECEIVING` vagy `DISCREPANCY` avizó. Az `ANNOUNCED` nem akadály, mert nincs mozgása; fájl a leltár alatt is feldolgozható **[J]**.

### 4.3 További állapotok

| Entitás | Átmenetek |
|---|---|
| Átvétel | `VALID` → `REVERSED` (visszakönyvelve); `VALID` → `COUNT_REQUESTED` (leltárra vár, tovább nem javítható) |
| Ismeretlen áru jelzése | `OPEN` → `RESOLVED`: átvették vagy a fuvarozó visszavitte, megjegyzéssel |
| Outbox sor | `PENDING` → `SENDING` → `SENT`; hiba esetén `PENDING`, a korlát után `FAILED`; `FAILED` → `PENDING` kézi újraindítással; megszakadt `SENDING` → `PENDING` |

A szállítmánynak nincs saját tárolt állapota, az avizóiból következik **[J]**. Csomag: `EXPECTED` → `ARRIVED` a kolli beolvasásakor, `ARRIVED` → `DONE` a „kolli kész” lépésnél, `DONE` → `ARRIVED` újranyitáskor, amíg az avizó `RECEIVING` **[K]**, az újranyitás **[J]**. Téves beolvasás visszavonható, amíg a kolli `ARRIVED`, és nincs betárolt tétele, nyitott jelzése vagy abból indult nyitott áthelyezése **[J]**. Ha a szállítmányból így nem marad átvett kolli, minden avizója visszaáll `ANNOUNCED` állapotba, és a szállítmány újra visszavonható **[K]**. Nem áll vissza, ha valamelyik avizóját már befejezték, vagy nyitott ismeretlenáru-jelzés van rajta **[J]**. Ha az akadály később szűnik meg, a kolli ismételt beolvasása és visszavonása állítja vissza.

## 5. Adatigény

**[J]** Minden tulajdonoshoz kötött entitásnál kötelező a tulajdonos, és összetett idegen kulcs védi **[K]**. A csatorna, a bejövő fájl és a szállítmány több tulajdonosé is lehet, ezért nincs tulajdonosa; a csak saját tulajdonost látó felhasználó ezeket kizárólag a saját avizóján át, a többi tulajdonos adatai nélkül látja.

| Entitás | Kötelező adatok | Egyediség és szabály |
|---|---|---|
| Csatorna | engedélyezett tulajdonosok a beszállító-azonosítójukkal és a várt vevőazonosítóval; irány, típus, formátum, elérés, mappa, fájlnévminta, teljességi módszer, aktív | A titok a `config/local.php`-ban, itt csak a kulcsneve. SFTP-nél kiszolgálókulcs, FTPS-nél tanúsítvány-ellenőrzés kötelező **[K]** |
| Bejövő fájl | csatorna, eredeti név, tárolt név, méret, SHA-256, állapot, próbálkozások száma, időpontok; elvetésnél felhasználó és indok | SHA-256 |
| Fájlhiba | fájl, próbálkozás, kód, üzenet; sor, mező, kapott érték, tulajdonos, ahol értelmezett | Csak bővíthető |
| Szállítmány | eredet (`FILE`, `MANUAL`), szállítmányazonosító; fájlból a bejövő fájl, a szállító, a rendszám és a kezdőnap | Bejövő fájl + szállítmányazonosító |
| Avizó | szállítmány, tulajdonos, állapot; lezáráskor vagy visszavonáskor felhasználó, időpont, megjegyzés | Szállítmány + tulajdonos; tulajdonos + szállítmányazonosító |
| Beszállítói számla | avizó, tulajdonos, számlaszám | Tulajdonos + számlaszám |
| Kolli (csomag) | avizó, tulajdonos, számla, kolliazonosító, típus, sorszám, eredet, állapot; átvételi zóna, átvevő és időpont; a készre jelentő és az időpont. Nem avizált kollinál a számla üres lehet | Avizó + kolliazonosító |
| Avizótétel | avizó, csomag, tulajdonos, cikk, eredet (`ADVISED`, `UNADVISED`), beszerzési dokumentum és tétele, érték és pénznem; várt, átvett, ebből sérült és visszatartott mennyiség, leltárra váró különbség | Avizáltnál csomag + beszerzési dokumentum + tétel, nem avizáltnál csomag + cikk. Mennyiség nem negatív; sérült + visszatartott ≤ átvett. Csomag nélkül talált áruhoz a jogosult gyűjtőcsomagot vesz fel |
| Átvétel | kolli, tulajdonos, cikk, készletművelet, mennyiség, állapot; javításnál indok, felhasználó, időpont, visszakönyvelő művelet, helyettesítő átvétel. A hely, a készletállapot, az átvevő és az időpont a készletműveletből olvasható | A készletművelet egyedi |
| Átvétel elosztása | átvétel, avizótétel, mennyiség | Átvétel + tétel; csak bővíthető |
| Ismeretlen áru jelzése | tulajdonos, avizó, leírás, mennyiség, jelző, állapot | – |
| Outbox sor | tulajdonos, csatorna, típus, hivatkozás, fájlnév, tartalom, állapot, próbálkozások, következő időpont, utolsó hiba | Típus + hivatkozás |

**Következmények a meglévő sémára és kódra:**

- **2026-12-27-i átállás:** a kolli új `DONE` állapotot, átvételi zónát, készre jelentőt és időpontot kap; a „nem fér el” jelzés átvételi hely helyett a kollira hivatkozik; az áthelyezési feladat kint lévő mennyisége és helye megszűnik; `RECEIVING` helyen `CHECK` tiltja a készletet. Az átállás migrációval történik, feltétele, hogy `RECEIVING` helyen ne álljon készlet. A korábbi, `RECEIVING` helyre szóló naplósorok változatlanok maradnak.

- A leltárkérés új oka a `RECEIPT_ERROR`, hivatkozással az átvételre. Az okot ma `CHECK` korlátozza, ezért új migráció kell.
- A `REVERSAL` sémája megfelel: teljes mennyiséget és egyszeri visszakönyvelést enged. A `StockMovementService` új művelete a javítás, amelynek eredménye két készletműveletet is megnevezhet.
- A `StockMovementService` ma nem kapja meg az `InboundGateway`-t, csak a kivezetés ellenőrzése; a függőség bővül.
- Az `AuditLog::record()` ma felhasználót és `request_id`-t feltételező hívásokra készült; a CLI-folyamathoz felhasználó nélküli változat kell.
- Új jogosultságok, szerepkör-hozzárendelések és táblaszintű jogok migrációval és a `02_app_grants.sql` bővítésével.

**Egyeztethetőség.** Teszt ellenőrzi, hogy minden tételnél az átvett mennyiség egyenlő a `VALID` és `COUNT_REQUESTED` átvételekből rá osztott darabok összegével, minden átvételnél az elosztás összege egyenlő az átvétel mennyiségével, és hogy kollinként és cikkenként az átvett mennyiség megegyezik a kollira hivatkozó mozgások előjeles összegével. A `REVERSAL` is a kollira hivatkozik.

## 6. Kivételek kezelése

A 3. szakaszban részletezett esetek itt nem ismétlődnek. **[J]**

| Eset | Kezelés |
|---|---|
| Félig feltöltött fájl | Nem töltődik le, a következő futás újra megnézi |
| Távoli kiszolgáló nem elérhető, vagy a kulcsa megváltozott | Nincs letöltés, a hiba megjelenik a listán, a többi csatorna feldolgozása folytatódik |
| Zárolási időtúllépés vagy deadlock befogadáskor | Legfeljebb 3 próbálkozás **[K]**, utána a fájl `RECEIVED` marad, a következő futás folytatja; nem számít tartalmi hibának |
| Rossz cikk szkennelése | „A cikk nem szerepel az avizón”, könyvelés nélkül; idegen tulajdonos azonos kódú cikke nem jelenik meg |
| Egy kód az egyik cikk vonalkódja és egy másik cikkszáma | Elutasítás, az admin javítja a törzsadatot (`ITEM_AMBIGUOUS`). Betároláskor csak a kollin belüli kétértelműség számít |
| Az átvételi zóna megtelt | A dolgozó másik zónát olvas be, és oda rakja a következő kollit |
| `COUNTING`, `LOCKED` vagy `INACTIVE` átvételi zóna vagy célhely | Elutasítás az ok megnevezésével |
| Hálózati hiba igazoláskor | Az eszköz ugyanazzal a `request_id`-val ismétel |
| Nincs beállított kimenő csatorna lezáráskor | A lezárás sikerül, az outbox sor várakozik, és hibaként látható |
| Képletként értelmezhető szöveg a kimenő CSV-ben | A `=`, `+`, `-`, `@` kezdetű szövegmező aposztrófot kap **[K]**; ezt a tulajdonosnak átadott formátumleírás tartalmazza |

## 7. Elfogadási kritériumok

**Bejövő fájl**

- **AC-39** Adott egy hibátlan fájl két szállítmánnyal. Amikor feldolgozzák, akkor szállítmányonként egy `ANNOUNCED` avizó jön létre, a fájl az `archive` mappába kerül, és nem jön létre készlet vagy mozgás. Ha bármelyik szállítmány hibás, egyik sem jön létre.
- **AC-40** Adott egy átnevezésre váró vagy még növekvő méretű fájl. Amikor a letöltő fut, akkor a fájlhoz nem nyúl.
- **AC-41** Adott egy `PROCESSED` fájl. Amikor azonos tartalom más néven érkezik, akkor az avizó nem változik, és új fájlrekord sem jön létre.
- **AC-42** Adott egy fájl, amelynek 2. sorában ismeretlen a cikkszám, 3. sorában `10,5` a mennyiség. Amikor feldolgozzák, akkor avizó nem jön létre, a fájl `FAILED`, és mindkét hiba sorral és mezővel látható.
- **AC-43** Adott egy `ITEM_UNKNOWN` hibájú fájl. Amikor a cikket létrehozzák és a fájlt újraindítják, akkor létrejön az avizó, és az előző próbálkozás hibái megmaradnak.
- **AC-44** Adott egy csatorna, amelyen csak T1 és T2 beszállító-azonosítója van beállítva. Amikor T3 kolliját is tartalmazó fájl érkezik rajta, akkor `OWNER_MISMATCH` a hiba, és egyik tulajdonosnál sem jön létre avizó.
- **AC-45** Adott kisbetűs cikkszám a fájlban és nagybetűs a törzsben. Amikor feldolgozzák, akkor a tétel a meglévő cikkhez kötődik.
- **AC-46** Adott egy feldolgozás, amely az avizó véglegesítése után, a fájl áthelyezése előtt megszakad. Amikor a folyamat újraindul, akkor a fájl `archive` helyre kerül, és második avizó nem jön létre.
- **AC-47** Adott egy `warehouse_worker`. Amikor hibás fájlt indítana újra, akkor 403 a válasz.

**Avizó**

- **AC-48** Adott egy rögzített beszállítói számla. Amikor más tartalmú fájl ugyanazt a számlát is tartalmazza, akkor a teljes fájl `INVOICE_DUPLICATE`, és a meglévő avizó változatlan, bármilyen állapotú.
- **AC-49** Adott egy szállítmány `ANNOUNCED` avizókkal. Amikor a `warehouse_manager` indokkal visszavonja, akkor minden avizója `CANCELLED`, és átvétel nem könyvelhető rá; átvett kolli után nem vonható vissza.
- **AC-50** Adott két fájl azonos tulajdonossal és számlaszámmal. Amikor egyszerre dolgozzák fel őket, akkor pontosan az egyikből jön létre avizó.
- **AC-51** Adott egy `PHASING_OUT` cikk. Amikor új avizó érkezik rá, akkor a teljes fájl `ITEM_NOT_ACTIVE` hibára fut.
- **AC-52** Adott egy fájl, amelynek egyik kollijában ugyanaz a cikk két beszerzési tétellel, 4 és 3 darabbal szerepel. Amikor feldolgozzák, akkor két külön tétel jön létre. Amikor a dolgozó 6 darabot igazol, akkor egy `RECEIPT` készül, és a tételek átvett mennyisége 4 és 2.
- **AC-53** Adott egy `PHASING_OUT` cikk készlet nélkül, nyitott avizóval. Amikor `DISCONTINUED` állapotot állítanának be, akkor a kérés elutasítva, és a válasz megnevezi az avizót.
- **AC-54** Adott egy `ACTIVE` cikk. Amikor a befogadás és a `PHASING_OUT` beállítása egyszerre fut, akkor vagy a befogadás véglegesül előbb és az avizó érvényes, vagy a fájl `ITEM_NOT_ACTIVE`; `DISCONTINUED` cikkre nyitott, fájlból származó avizó egyik sorrendben sem marad.

**Átvétel**

- **AC-55** Adott egy átvett kolli 100 darabos tétellel és a cikk L standard helye. Amikor 60, majd 40 darabot tárolnak be, akkor két `RECEIPT` készül, L 100 darab, az avizó `RECEIVING`.
- **AC-56** Adott 100 várt és 90 átvett darab. Amikor 15 darabot könyvelnének megerősítés nélkül, akkor nincs könyvelés, és a válasz közli a várt 100 és az új 105 darabot; megerősítve a 15 darab könyvelődik.
- **AC-57** Adott egy tétel. Amikor 3 darabot sérültként könyvelnek, akkor csak `BLOCKED` hely fogadható el; ott 3 darab `DAMAGED` készlet áll, és a tétel sérült mennyisége 3.
- **AC-58** Adott egy kérés, amely idegen `owner_id` vagy `advised` értéket is tartalmaz. Amikor feldolgozzák, akkor a könyvelés kizárólag az avizótétel adatai szerint történik.
- **AC-59** Adott egy `ACTIVE` állapotban avizált, azóta kifutó cikk. Amikor kipakolják, akkor `AVAILABLE` készletként a standard helyére kerül; ugyanez a cikk nem avizált tételként csak `BLOCKED` helyre, `ON_HOLD` állapottal.
- **AC-60** Adott az avizón nem szereplő cikk. Amikor a `warehouse_worker` átvenné vagy tételt venne fel, akkor a kérés elutasítva; a `trouble_shooter` által felvett tételre a dolgozó könyvelhet.
- **AC-61** Adott egy `warehouse_worker` vagy `admin`. Amikor kézi avizót hozna létre, akkor 403 a válasz.
- **AC-62** Adott T1 áruja egy `NEW_PART` vagy `BLOCKED` helyen. Amikor T2 kollijából könyvelnének oda, akkor a kérés elutasítva, és az üzenet T1-et nem nevezi meg.
- **AC-63** Adott 100 várt darab, eddig 0 átvétellel. Amikor két dolgozó egyszerre 60-60 darabot igazol, akkor az egyik könyvelődik, a másik megerősítést kér; megerősítés után az átvett mennyiség 120.
- **AC-64** Adott egy sikeres átvétel. Amikor ugyanaz a `request_id` újra beérkezik, akkor a készlet és az átvett mennyiség nem változik, és a válasz az eredeti.
- **AC-65** Adott egy átvétel, amely a mozgás könyvelése után, az avizó léptetésekor hibára fut. Amikor visszagördül, akkor a készlet, a napló, az átvételi sor és a tétel mennyisége is az eredeti.

**Kolli**

- **AC-82** Adott egy `EXPECTED` kolli. Amikor a dolgozó beolvassa, akkor `ARRIVED`, a szállítmány avizói `RECEIVING` állapotúak, és készlet vagy mozgás nem jön létre.
- **AC-89** Adott egy szállítmány, amelyből egyetlen kolli `ARRIVED`, készletre vett tétel nélkül. Amikor a dolgozó visszavonja a kolli átvételét, akkor a szállítmány minden avizója `ANNOUNCED`, és a szállítmány visszavonható. Más átvett kolli, befejezett avizó vagy nyitott ismeretlenáru-jelzés mellett az állapot nem változik.
- **AC-83** Adott egy átvett, 12 soros kolli. Amikor 8 sort betárolnak, akkor pontosan 8 `RECEIPT` van, a kolli haladása 8/12, a 8 sor készlete a célhelyen azonnal használható, a hátralévő 4 sor később is betárolható.
- **AC-84** Adott egy `EXPECTED` kolli. Amikor tételt vennének belőle készletre, akkor a kérés elutasítva.
- **AC-85** Adott T1 és T2 egy-egy kollija ugyanazon a kamionon. Amikor mindkettőt az R1 zónába olvassák be, akkor mindkettő `ARRIVED`; a zónának nincs tulajdonosa és készlete.
- **AC-86** Adott egy szállítmány T1 egyező és T2 hiányos avizójával. Amikor a dolgozó befejezi, akkor T1 avizója `CLOSED` egy visszajelzéssel, T2 avizója `DISCREPANCY` visszajelzés nélkül.
- **AC-87** Adott egy `owner_user` T1-hez. Amikor közös szállítmányt, kollit vagy fájlhibát kér le, akkor T2 tételei, darabszámai és hibái nem szerepelnek a válaszban.

- **AC-88** Adott egy tétel értékkel. Amikor `inbound.view_value` jog nélküli felhasználó kéri le, akkor a válasz az értéket és a pénznemet nem tartalmazza.

- **AC-158** Adott egy átvételi zóna. Amikor bármely művelet alkatrészt könyvelne oda, akkor a kérés elutasítva; az adatbázis is tiltja a készletet `RECEIVING` helyen.
- **AC-159** Adott egy új kolli átvétele. Amikor zóna nélkül, vagy nem `RECEIVING` típusú vagy nem `ACTIVE` helyre olvasnák be, akkor a kérés elutasítva, a kolli `EXPECTED` marad.
- **AC-160** Adott egy kolli, amelynek 10 várt darabjából 8-at betároltak. Amikor a dolgozó készre jelentené, akkor a felület a 2 darab hiányt kiírja, és megerősítés után a kolli `DONE`; további könyvelés csak újranyitás után lehetséges.
- **AC-161** Adott egy kolli, amelyhez nyitott „nem fér el” jelzés vagy abból indult nyitott áthelyezés tartozik. Amikor készre jelentenék, akkor a kérés elutasítva, és a válasz megnevezi az akadályt.
- **AC-162** Adott egy szállítmány egy `ARRIVED` kollival. Amikor befejeznék, akkor a kérés elutasítva, és a válasz megnevezi a kollit; `DONE` után a befejezés lehetséges, az `EXPECTED` kollik hiányként jelennek meg.
- **AC-163** Adott egy átvett kolli 100 várt darabbal, amelyből 30-at betároltak. Amikor a „beérkezett, betárolásra vár” kimutatást lekérik, akkor 70 darab szerepel benne; `DONE` után nem szerepel. Az `owner_user` csak a saját tulajdonosának sorait látja.
- **AC-164** Adott egy átvett, készletre még nem vett áru. Amikor rendelésre foglalnák, akkor a kérés elutasítva.
- **AC-165** Adott két dolgozó ugyanazon a kollin. Amikor az egyik készre jelenti, miközben a másik könyvel, akkor a könyvelés vagy beleszámít az összegzésbe, vagy készlethatás nélkül elutasított.

**Javítás**

- **AC-66** Adott 100 darabos könyvelés az L standard helyen, foglalás nélkül. Amikor 90-re javítják, akkor L 90, a betárolt mennyiség 90, a napló egy +90 `RECEIPT` és egy −100 `REVERSAL` sorral bővül, az eredeti sor változatlan.
- **AC-67** Adott ugyanez a könyvelés, de L-en 85 darab foglalt. Amikor 90-re javítják, akkor L 90/85, a betárolt mennyiség 90.
- **AC-68** Adott ugyanez a könyvelés, de L-en 95 darab foglalt. Amikor 90-re javítják, akkor nincs mozgás, leltárkérés jön létre L-re, és a visszajelzésben 90 szerepel.
- **AC-69** Adott egy már javított átvétel. Amikor ugyanazt újra javítanák, akkor a kérés elutasítva.
- **AC-70** Adott a cikkre nyitott „nem fér el” jelzés. Amikor a könyvelését javítanák, akkor a kérés elutasítva.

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
| l | Több tulajdonos egy kamionon | Lehet, egy fájlban is; a tulajdonost a kollifejléc beszállító-azonosítója adja, ezért egy kolli egy tulajdonosé (2026-12-25) |
| m | Csomagonkénti átvétel | A kolli átvétele és a tételek könyvelése külön lépés |
| n | Számla és kamion | Egy számla egy kamionon érkezik, egy kamionon több számla lehet; a feladónál maradt kollit az alkalmazás nem kezeli külön |
| a | Fájlformátum | A 3.2 szerint, a mintafájl alapján; egy fájlban több szállítmány is lehet (2026-12-25) |
| p | Kolliban többször szereplő cikk | A dolgozó az összesített darabszámot igazolja, a rendszer sorrendben osztja szét (2026-12-25) |
| q | Tételérték | Tároljuk, külön jogosultsággal olvasható (2026-12-25) |
| s | Kolli azonosítása | A kollin külső vonalkód vagy QR-kód és felirat is van, a fájlban érkező kolliazonosítóval; a kód csak az azonosítót tartalmazza, más adatot nem (2026-12-25). Olvashatatlan kódnál a dolgozó a feliratról beírja **[J]** |
| t | Hol keletkezik a készlet | A kolliból való betároláskor, közvetlenül a célhelyen. Az átvételi zónába csak kollik kerülnek, több tulajdonosé is; az eltérés kipakoláskor derül ki (2026-12-27) |
| u | Kolli kész | A kipakolást kollinként le kell zárni; a szállítmány átvétele akkor fejezhető be, ha minden megérkezett kolli kész, a hiányzók pedig jelöltek (2026-12-27) |
| v | A kolli útja a zóna és a polcok között | Nem szkenneljük (2026-12-27) |

### Nyitott

A javaslat érvényes, amíg nincs döntés.

| # | Kérdés | Javaslat |
|---|---|---|
| r | Kik láthatják a tételértéket? | `purchaser`, `purchasing_manager`, `admin` |

### Nem kért ötletek

Ezek nem részei a hatókörnek:

- hibajelentő fájl küldése a tulajdonosnak a sikertelenül feldolgozott avizóról;
- figyelmeztetés a várható napon túl nyitva maradt avizókra;
- fénykép csatolása a sérült áruhoz.
