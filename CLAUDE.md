# Autóalkatrész-raktári készletnyilvántartó (multi-tenant WMS)

Több készlettulajdonos (megbízó) közös raktárban tárolt autóalkatrész-készletének elkülönített kezelése a beérkeztetéstől a kiszállításig.

## Technikai keretek (nem alku tárgya)

- **Backend:** vanilla PHP 8.4+, `declare(strict_types=1)` minden fájlban, PDO. Nincs Composer-csomag, nincs framework. A PHP-hez csomagolt kiterjesztések használhatók (pdo_mysql, curl, ftp, openssl, mbstring, intl).
- **Adatbázis:** MySQL 8.4, InnoDB, `utf8mb4`, strict `sql_mode`, idegen kulcsok.
- **Frontend:** vanilla HTML5, CSS3, ES6+ modulok, Fetch API. Nincs npm, nincs build lépés.
- **Környezet:** nincs CDN és külső szolgáltatás; font, ikon, minden asset helyben van. Kivétel: a partnerek konfigurált FTP/SFTP végpontjai.
- **Nyelv:** kód, tábla- és oszlopnevek angolul; a felület és a hibaüzenetek magyarul.
- **Idő:** tárolás UTC-ben, megjelenítés `Europe/Budapest` szerint.

## Fogalmak

| Fogalom | Kódban | Jelentés |
|---|---|---|
| Tulajdonos | `owner` | Megbízó, a tenant. Az övé a cikk, a készlet és a rendelés. |
| Partner | `partner` | A tulajdonos vevője vagy rendelésbeadója. |
| Fuvarozó | `carrier` | A szállítást végző partner, ő kapja a HU-adatfájlt. |
| Cikk | `item` | Alkatrész; a cikkszám tulajdonosonként egyedi. |
| Összerendelés | `location_assignment` | Egy tulajdonos egy cikkének és a standard tárhelyének tartós kapcsolata, készlettől függetlenül. |
| Tárhely | `location` | Vonalkódos raktári hely, típussal (`RECEIVING`, `NEW_PART`, `STORAGE`, `PACKING`, `SHIPPING`, `BLOCKED`). A `RECEIVING` átvételi zóna: csak kollik állnak benne, készlet soha. |
| Készlet | `stock` | Aktuális mennyiség tulajdonos + cikk + tárhely + HU + állapot szerint. |
| Készletmozgás | `stock_movement` | Megváltoztathatatlan naplósor minden készletváltozásról. |
| Handling unit | `handling_unit` (HU) | Azonosított szállítási egység (doboz, raklap). |

## Üzleti folyamatok

1. **Beérkeztetés:** FTP-fájl → validálás → szállítmány-avizó → kolli lerakása az átvételi zónába (`RECEIVING`). Készlet eddig nem keletkezik.
2. **Betárolás a kolliból:** kolli → cikk → darabszám → a cikk standard helye. A készlet itt, közvetlenül a célhelyen jön létre, és az okmánytól való eltérés is itt derül ki. Standard tárhely nélküli cikk: kolli → `NEW_PART` → `STORAGE`; sérült áru: kolli → `BLOCKED`. Utána „kolli kész”, majd a szállítmány befejezése.
3. **Rendelés:** a partner FTP-fájlban adja be → validálás → foglalás → időzített komissiózás a kért szállítási idő szerint.
4. **Komissiózás:** kigyűjtés → `PACKING`. A hiányt jelölni kell, csendben részteljesíteni tilos.
5. **Csomagolás, kiszállítás:** HU létrehozása → tartalom rögzítése → feladás → HU-adatfájl a fuvarozónak SFTP-n.
6. **Belső mozgatás:** áthelyezés és zárolás/feloldás, a be- és kiszállítástól függetlenül. Az áthelyezés kétlépéses: elindítás, majd a fizikai mozgatás után a raktári dolgozó igazolása.
7. **Leltár:** kijelölés → vakszámlálás → eltérés → jóváhagyás → korrekciós mozgás. A számláló nem hagyhatja jóvá a saját eltérését. Számlálás alatt a tárhely mozgatásra zárolt.
8. **Riportok:** legalább készlet, mozgásnapló, be- és kiszállítás, leltáreltérés, interfészhibák.

Rendelés állapotai: `RECEIVED → ALLOCATED → RELEASED → PICKING → PICKED → PACKED → SHIPPED`, valamint `CANCELLED` (feladás előtt). Az állapotátmenetet a domain réteg ellenőrzi, nem a felület.

## Szerepkörök

| Szerepkör | Hatókör |
|---|---|
| `admin` | Felhasználók, törzsadatok, interfészek beállítása |
| `warehouse_manager` | Minden tulajdonos készlete, hullámindítás, áthelyezés indítása, selejtezés, leltárjóváhagyás |
| `warehouse_worker` | Mobil felület: a raktári feladatok végrehajtása |
| `trouble_shooter` | Kivételek kezelése: „nem fér el” jelzés rendezése, áthelyezés indítása, új cikk méreteinek felvétele és standard helyének kijelölése, cikk–tárhely összerendelés felbontása |
| `purchaser` | A hozzárendelt tulajdonosok cikkeinek kezelése; egy beszerzőhöz több tulajdonos, egy tulajdonoshoz több beszerző tartozhat |
| `purchasing_manager` | Minden tulajdonos cikkeinek kezelése |
| `owner_user` | Csak a hozzárendelt tulajdonos(ok) adatai, olvasás és riport |
| `auditor` | Napló és riportok, csak olvasás |

A kód jogosultságot ellenőriz (pl. `stock.move`), nem szerepkörnevet. Alapértelmezés: tiltás.

## Mappaszerkezet

```
public/                 # az EGYETLEN webről elérhető mappa
  index.php             # front controller
  assets/css/  assets/js/{core,desktop,mobile}/  assets/img/
src/                    # App\ névtér, saját PSR-4 autoloader
  Core/                 # Router, Request, Response, Database, Session, Csrf, Auth, Logger
  Http/Controllers/     # vékony: bemenet → service → válasz
  Http/Middleware/
  Domain/<Modul>/       # Service, Repository, értékobjektumok
                        # Modulok: Tenant, Item, Location, Stock, Inbound, Order,
                        #          Picking, Shipping, Inventory, Report, User
  Interface/            # Transport/ (Local, Ftp, Sftp), Parser/, Export/, Outbox/
views/{desktop,mobile}/ # PHP sablonok, SQL és üzleti logika nélkül
config/                 # config.php; a titkok a config/local.php-ban (nem verziózott)
database/migrations/    # NNNN_leiras.sql, csak előre; database/seeds/
bin/                    # CLI belépési pontok cronhoz: migrate, import, release-waves, send-outbox
storage/                # inbound/ processing/ archive/ error/ outbound/ logs/
tests/                  # saját futtató: Unit/ Integration/ fixtures/
docs/                   # specifikációk, fájlformátumok, döntések
```

Hívási irány: Controller → Service → Repository → PDO. SQL csak Repositoryban lehet, tranzakciót csak Service nyit.

## Adatintegritás (kötelező)

1. **Egyetlen kapu:** a `stock` táblát kizárólag a `StockMovementService` módosítja. Ez vonatkozik az importra, a leltárra és az adminfunkciókra is.
2. **Egy tranzakció:** a készletváltozás, a `stock_movements` sor és a kapcsolódó feladat állapota együtt véglegesül, vagy együtt gördül vissza.
3. **Zárolás:** `SELECT … FOR UPDATE` előbb az érintett tárhelyekre, majd a készletsorokra, mindkettőnél növekvő `id` sorrendben; az ellenőrzés a zárolás után történik. Deadlock (1213) és lock timeout (1205) esetén teljes `ROLLBACK`, majd legfeljebb 3 próbálkozás.
4. **Nincs negatív készlet:** ellenőrzés a service-ben, és `CHECK (quantity >= 0)`, `CHECK (reserved_quantity BETWEEN 0 AND quantity)` az adatbázisban.
5. **Tulajdonosi elkülönítés:** minden tulajdonoshoz kötött táblában `owner_id NOT NULL`, és összetett idegen kulcs, pl. `(owner_id, item_id) → items(owner_id, id)`. Egy HU-ban és egy tárhelyen csak egy tulajdonos készlete lehet, és egy tárhelyen egyszerre csak egy cikkszámé, a `NEW_PART` és `BLOCKED` helyen is; a `RECEIVING` zónában készlet nem állhat, bármelyik tulajdonos kollija lerakható oda; a tárhely aktuális tulajdonosa a `locations.owner_id` (összerendelés és készlet nélküli helynél `NULL`), a készletsor pedig összetett idegen kulccsal kötődik hozzá: `(owner_id, location_id) → locations(owner_id, id)`. A standard tárhelyeket a `location_assignments` tábla rendeli cikkhez, `UNIQUE (owner_id, item_id)` és `UNIQUE (location_id)` kulccsal.
6. **Változtathatatlan napló:** a `stock_movements` és az `audit_log` csak bővíthető; javítás ellentétes mozgással. Az alkalmazás DB-felhasználójának nincs `UPDATE`/`DELETE` joga rajtuk (ezért táblaszintű `GRANT` kell).
7. **Egyeztethetőség:** a készlet mindig egyenlő a mozgások előjeles összegével. Ezt teszt ellenőrzi.
8. **Mennyiség:** egész darabszám, soha nem `float`.
9. **NULL az egyedi kulcsban:** a MySQL több `NULL`-t is enged `UNIQUE` kulcsban, ezért opcionális kulcsmezőhöz (pl. HU) generált, nem `NULL` oszlop kell.
10. **Ismételt kérés:** a mobil mozgáskérések egyedi `request_id`-t küldenek; ugyanaz az azonosító nem könyvelhet kétszer.

## Fájlinterfészek (kötelező)

- Csak teljesen feltöltött fájl dolgozható fel (átnevezési konvenció vagy stabil méret). Útja: `inbound → processing → archive | error`.
- Duplikációvédelem kétszer: a fájl SHA-256 lenyomata és az üzleti kulcs (szállítmánynál tulajdonos + számlaszám és tulajdonos + szállítmányazonosító, egyébként tulajdonos + külső bizonylatszám).
- Hibás fájl semmit nem könyvel részlegesen; a hiba sor- és mezőszinten naplózott, a felületen látható és újraindítható.
- Bejövő kolli listában (formátuma: `docs/spec-02-beerkeztetes.md` 3.2) több kamion és több tulajdonos is lehet. A tulajdonost a kollifejléc beszállító-azonosítója adja, a csatorna beállítása szerint; egy kolli egy tulajdonosé. Ismeretlen azonosítónál a teljes fájl hibás.
- Kimenő fájl outbox táblán át megy: a tranzakció csak sort ír, a küldést külön CLI-folyamat végzi. Tranzakció alatt tilos a hálózati művelet.
- SFTP-nél kötelező a kiszolgálókulcs, FTPS-nél a tanúsítvány ellenőrzése. A küldés ideiglenes néven, majd átnevezéssel történik.
- A cron-folyamatok zárral védettek a párhuzamos futás ellen.

## Biztonság (kötelező)

- **SQL:** csak prepared statement, `ATTR_EMULATE_PREPARES = false`, `ERRMODE_EXCEPTION`. Dinamikus oszlop- vagy rendezésnév csak engedélyezési listából.
- **Jogosultság:** minden végponton szerveroldali ellenőrzés; a tulajdonosi szűrő a munkamenetből származik, nem a kérésből. Idegen tulajdonos rekordjára 404 a válasz.
- **CSRF:** minden állapotváltoztató kérésnél token (`X-CSRF-Token` fejléc vagy rejtett mező), `hash_equals` összehasonlítással. GET nem módosít adatot.
- **Munkamenet:** `HttpOnly`, `Secure`, `SameSite=Lax`, `use_strict_mode`; új azonosító belépéskor és jogosultságváltáskor; tétlenségi és abszolút lejárat.
- **Jelszó:** `password_hash` / `password_verify`; a belépési kísérletek korlátozva és naplózva.
- **XSS:** sablonban `e()` (`htmlspecialchars`), JS-ben `textContent`; adatot tilos `innerHTML`-be írni. CSP: `default-src 'self'`, inline script és style nélkül.
- **Fájlok:** a kapott fájlnév nem megbízható (útvonal-ellenőrzés); XML-nél külső entitások tiltva; CSV-exportnál képletinjektálás elleni védelem.
- **Titkok:** nem kerülnek kódba, naplóba vagy verziókezelésbe. A felhasználó általános hibaüzenetet kap, a részlet a naplóba megy.

## Kódolási szabályok

- PSR-12 formázás; `final` osztályok, `readonly` értékobjektumok, `enum` az állapotokhoz; típusos paraméter és visszatérés mindenhol.
- Függőségek konstruktoron át; nincs globális állapot és singleton.
- JSON válasz: `{"data": …}` vagy `{"error": {"code": "…", "message": "…"}}`, helyes HTTP-státusszal.
- Lefuttatott migrációt nem módosítunk, újat írunk. A MySQL DDL implicit commitot végez, ezért egy migráció egy kis lépés.

## Parancsok

Az első fejlesztési lépésben készülnek el; addig csak a szintaxis-ellenőrzés és a fejlesztői szerver használható.

```bash
php -l <fájl>                      # szintaxis-ellenőrzés
php -S localhost:8000 -t public    # fejlesztői szerver
php bin/migrate.php                # migrációk
php bin/create-admin.php           # az első admin létrehozása
php tests/run.php [szűrő]          # tesztek (külön tesztadatbázison)
```

## Munkamenet az agentekkel

`wms-analyst` (specifikáció) → `backend-developer` → `frontend-developer` → `test-engineer` → `security-reviewer`

- Új modul specifikációval indul, elfogadási kritériumokkal. Az elemző csak olvas, ezért a specifikációt a fő munkamenet menti a `docs/` mappába.
- A backend és a frontend között a `docs/api.md` a szerződés.
- Készletmozgást, jogosultságot vagy fájlinterfészt érintő változás csak zöld tesztekkel és `security-reviewer` átnézéssel kész.

## Eldöntött kérdések

- Nincs sarzs-, sorozatszám- és lejáratkövetés, és nincs FIFO: egy cikk darabjai felcserélhetők.
- Eltérő tulajdonosok készlete mindig külön tárhelyen van, azonos cikkszám esetén is.
- Standard tárhely (`STORAGE`) az, ahová készletre venni és ahonnan komissiózni lehet. Itt a tulajdonos–cikk–tárhely hármas egyedi: egy cikknek egy helye van, egy helyen egy cikk áll. A tulajdonos és a cikk így megadja a szedési helyet; a komissiózás alapja mindig vevői rendelés.
- Standard tárhely nélküli cikk áruja a `NEW_PART` zónába kerül; a `trouble_shooter` felveszi a méreteit, és szabad helyet rendel hozzá. Az összerendelés nulla készletnél is megmarad, amíg a cikket ki nem vezetik a beszerzési és értékesítési láncból; addig más cikk, vagy más tulajdonos azonos cikke nem kerülhet oda. Felbontani a `trouble_shooter` tudja, az adminisztráció jelzése alapján.
- **Átvételi zóna (2026-12-27):** a kamionról a kollik a `RECEIVING` zónába kerülnek, beolvasással; alkatrész ott nem könyvelhető. A készlet a kolliból való betároláskor keletkezik, a polcon. A megérkezett, de ki nem pakolt áru nem foglalható, külön kimutatásban látszik.
- **Ha a cikk nem fér el a helyén:** ami elfér, azt a dolgozó betárolja, a többi a kolliban marad, és jelzi → a `trouble_shooter` nagyobb szabad helyet választ, és elindítja a polcon lévő készlet áthelyezését → a dolgozó átviszi és igazolja → a maradék a kolliból az új helyre kerül. Második tárhely nem nyitható, fizikailag meg nem történt betárolás nem könyvelhető.
- A cikk életciklusa: `ACTIVE → PHASING_OUT → DISCONTINUED`. Kifutó cikkre új avizó nem fogadható, a maradék eladható.
- Áthelyezést a `trouble_shooter` és a `warehouse_manager` indíthat. A készlet, a foglalás és az összerendelés az igazoláskor kerül át; addig a forráshelyről nem lehet szedni.
- Nyitott „nem fér el" jelzés a cikk minden további mozgását blokkolja a lezárásáig (a megkezdett szedés befejezhető).
- Minden raktári szerepkör olvashatja az összes készletet; az `owner_user` csak a saját tulajdonosaiét.
- A cikkszám betűi létrehozáskor nagybetűssé alakulnak, felületen és importnál is.
- Zárolt áru selejtezése `warehouse_manager` joggal, kötelező indokkal. A cikkek méretét és súlyát tároljuk, a tárhelyekét nem.
- Az alapmodulok részletes szabályai: `docs/spec-01-alapmodulok.md`, a beérkeztetésé: `docs/spec-02-beerkeztetes.md`, a bejelentkezésé és felhasználókezelésé: `docs/spec-03-bejelentkezes.md`, a raktári képernyőké: `docs/spec-04-raktari-kepernyok.md`. Az ezeknél újabb, még át nem vezetett döntések: `docs/dontesek.md`.
- A rendszer az internettől elzárt belső hálózaton működik; belépés felhasználónévvel és jelszóval, kétlépcsős azonosítás nélkül. A HTTPS kötelező.
- Minden cikk darabonként szerepel a készleten. A folyadék egysége a kiszerelés (flakon, hordó), cikkenként egyetlen kiszereléssel; mértékegység-átváltás nincs.

## Nyitott kérdések

A zárójeles feltételezés érvényes, amíg nincs döntés; a döntés az előző szakaszba kerül.

1. Milyen a kiszállítási megrendelés és a kimenő fájlok formátuma? (a megrendelés ismert mezői: `docs/dontesek.md`; a kimenő CSV, UTF-8)
2. Ki üzemelteti az FTP-kiszolgálót? (az alkalmazás kliensként csatlakozik)
3. A „secure FTP" SFTP vagy FTPS? (SFTP)
4. Milyen eszközzel szkennelnek? (billentyűzetként működő vonalkódolvasó, folyamatos hálózattal)
