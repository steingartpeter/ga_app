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
| Tárhely | `location` | Vonalkódos raktári hely, típussal (`RECEIVING`, `STORAGE`, `PACKING`, `SHIPPING`, `BLOCKED`). |
| Készlet | `stock` | Aktuális mennyiség tulajdonos + cikk + tárhely + HU + állapot szerint. |
| Készletmozgás | `stock_movement` | Megváltoztathatatlan naplósor minden készletváltozásról. |
| Handling unit | `handling_unit` (HU) | Azonosított szállítási egység (doboz, raklap). |

## Üzleti folyamatok

1. **Beérkeztetés:** FTP-fájl → validálás → szállítmány-avizó → tényleges átvétel `RECEIVING` helyre. Az eltérést rögzíteni kell. A fájl feldolgozása önmagában nem hoz létre készletet, csak az átvétel.
2. **Betárolás:** `RECEIVING` → `STORAGE`, a cikk és a tárhely szkennelésével.
3. **Rendelés:** a partner FTP-fájlban adja be → validálás → foglalás → időzített komissiózás a kért szállítási idő szerint.
4. **Komissiózás:** kigyűjtés → `PACKING`. A hiányt jelölni kell, csendben részteljesíteni tilos.
5. **Csomagolás, kiszállítás:** HU létrehozása → tartalom rögzítése → feladás → HU-adatfájl a fuvarozónak SFTP-n.
6. **Belső mozgatás:** áthelyezés és zárolás/feloldás, a be- és kiszállítástól függetlenül.
7. **Leltár:** kijelölés → vakszámlálás → eltérés → jóváhagyás → korrekciós mozgás. A számláló nem hagyhatja jóvá a saját eltérését. Számlálás alatt a tárhely mozgatásra zárolt.
8. **Riportok:** legalább készlet, mozgásnapló, be- és kiszállítás, leltáreltérés, interfészhibák.

Rendelés állapotai: `RECEIVED → ALLOCATED → RELEASED → PICKING → PICKED → PACKED → SHIPPED`, valamint `CANCELLED` (feladás előtt). Az állapotátmenetet a domain réteg ellenőrzi, nem a felület.

## Szerepkörök

| Szerepkör | Hatókör |
|---|---|
| `admin` | Felhasználók, törzsadatok, interfészek beállítása |
| `warehouse_manager` | Minden tulajdonos készlete, hullámindítás, leltárjóváhagyás |
| `warehouse_worker` | Mobil felület: a raktári feladatok végrehajtása |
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
3. **Zárolás:** az érintett készletsorokat `SELECT … FOR UPDATE` zárolja, mindig növekvő `id` sorrendben; az ellenőrzés a zárolás után történik. Deadlock (1213) és lock timeout (1205) esetén teljes `ROLLBACK`, majd legfeljebb 3 próbálkozás.
4. **Nincs negatív készlet:** ellenőrzés a service-ben, és `CHECK (quantity >= 0)`, `CHECK (reserved_quantity BETWEEN 0 AND quantity)` az adatbázisban.
5. **Tulajdonosi elkülönítés:** minden tulajdonoshoz kötött táblában `owner_id NOT NULL`, és összetett idegen kulcs, pl. `(owner_id, item_id) → items(owner_id, id)`. Egy HU-ban csak egy tulajdonos készlete lehet.
6. **Változtathatatlan napló:** a `stock_movements` és az `audit_log` csak bővíthető; javítás ellentétes mozgással. Az alkalmazás DB-felhasználójának nincs `UPDATE`/`DELETE` joga rajtuk (ezért táblaszintű `GRANT` kell).
7. **Egyeztethetőség:** a készlet mindig egyenlő a mozgások előjeles összegével. Ezt teszt ellenőrzi.
8. **Mennyiség:** egész szám alapegységben, soha nem `float`.
9. **NULL az egyedi kulcsban:** a MySQL több `NULL`-t is enged `UNIQUE` kulcsban, ezért opcionális kulcsmezőhöz (pl. HU) generált, nem `NULL` oszlop kell.
10. **Ismételt kérés:** a mobil mozgáskérések egyedi `request_id`-t küldenek; ugyanaz az azonosító nem könyvelhet kétszer.

## Fájlinterfészek (kötelező)

- Csak teljesen feltöltött fájl dolgozható fel (átnevezési konvenció vagy stabil méret). Útja: `inbound → processing → archive | error`.
- Duplikációvédelem kétszer: a fájl SHA-256 lenyomata és az üzleti kulcs (tulajdonos + külső bizonylatszám).
- Hibás fájl semmit nem könyvel részlegesen; a hiba sor- és mezőszinten naplózott, a felületen látható és újraindítható.
- A tulajdonost a csatorna konfigurációja adja, a fájl tartalma csak megerősítheti.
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
php tests/run.php [szűrő]          # tesztek (külön tesztadatbázison)
```

## Munkamenet az agentekkel

`wms-analyst` (specifikáció) → `backend-developer` → `frontend-developer` → `test-engineer` → `security-reviewer`

- Új modul specifikációval indul, elfogadási kritériumokkal. Az elemző csak olvas, ezért a specifikációt a fő munkamenet menti a `docs/` mappába.
- A backend és a frontend között a `docs/api.md` a szerződés.
- Készletmozgást, jogosultságot vagy fájlinterfészt érintő változás csak zöld tesztekkel és `security-reviewer` átnézéssel kész.

## Nyitott kérdések

A zárójeles feltételezés érvényes, amíg nincs döntés; a döntés a `docs/` mappába és ide kerül.

1. Milyen a bejövő és kimenő fájlok formátuma? (CSV, UTF-8, tulajdonosonként beállítható mezőleképezéssel)
2. Ki üzemelteti az FTP-kiszolgálót? (az alkalmazás kliensként csatlakozik)
3. A „secure FTP" SFTP vagy FTPS? (SFTP)
4. Tárolható-e több tulajdonos készlete egy tárhelyen? (igen, külön készletsorokon)
5. Kell-e sarzs, sorozatszám vagy FIFO? (FIFO a beérkezés szerint; sarzs és sorozatszám nincs)
6. Milyen eszközzel szkennelnek? (billentyűzetként működő vonalkódolvasó, folyamatos hálózattal)
7. Van-e tört mennyiségű cikk, pl. folyadék? (nincs)
