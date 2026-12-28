# Adatbázis

MySQL 8.4, InnoDB, `utf8mb4`. Az üzleti szabályok forrása a `docs/spec-01-alapmodulok.md` és a `docs/spec-02-beerkeztetes.md`; ez a dokumentum azt írja le, hogyan jelennek meg a sémában.

## Telepítés

1. MySQL-rendszergazdaként: `database/setup/01_users.sql`. Létrehozza az adatbázist és a két felhasználót, és egyszer kiírja a generált jelszavakat.
2. A `config/local.example.php` másolata `config/local.php` néven, a jelszavakkal kitöltve.
3. `php bin/migrate.php`
4. MySQL-rendszergazdaként, alapértelmezett adatbázis megadása nélkül: `mysql < database/setup/02_app_grants.sql`. Minden új tábla után bővíteni kell, és újra futtatni.
5. A `storage` mappa a webkiszolgáló PHP-folyamatának tulajdonába kerül, a csoport és mások jogai nélkül: `chmod -R go= storage`. A cron-folyamatok ugyanezzel a felhasználóval futnak. A `config/local.php` is csak neki legyen olvasható.
6. Webkiszolgáló: lásd lent.
7. Az első admin, ugyanazzal a felhasználóval: `php bin/create-admin.php <felhasználónév> "<megjelenített név>"`. A parancs egyszer kiírja az ideiglenes jelszót, amely 72 óráig érvényes; a kimenetet ne irányítsd fájlba. Ha később egyetlen admin sem tud belépni: `php bin/create-admin.php --reset <felhasználónév>`.

### Webkiszolgáló

- A gyökérmappa a `public/`; semmi más nem lehet elérhető. A létező statikus fájlt a kiszolgáló adja, minden más kérés a `public/index.php` fájlhoz megy. Más PHP-fájl nem futtatható.
- **HTTPS kötelező:** a süti `Secure` jelzésű, ezért titkosítatlan kapcsolaton nem lehet belépni. A HTTP-kéréseket a kiszolgáló HTTPS-re irányítsa át. Belső hálózaton a saját hitelesítő szervezet tanúsítványa is megfelel, ha az eszközök elfogadják.
- Az első HTTPS-válasz után a böngésző egy évig csak HTTPS-en éri el a gépnevet (`Strict-Transport-Security`), és a tanúsítványhibát sem engedi átlépni. A megbízható tanúsítványnak ezért az éles indulás előtt készen kell lennie, a megújításáról gondoskodni kell.
- A PHP válaszai tartalmazzák a biztonsági fejléceket; a statikus fájlokra a kiszolgáló tegye rá az `X-Content-Type-Options: nosniff` fejlécet.
- Fordított proxy mögött a `config/local.php` `security.trusted_proxies` listájába a proxy IP-címe kell. Enélkül minden felhasználó a proxy címén osztozik, és 30 hibás próbálkozás mindenki belépését 15 percre leállítja.
- IPv6-nál a korlát az első 64 bitre szól, ez rendszerint egy teljes helyi hálózat. Ha a raktár eszközei IPv6-on érnék el a kiszolgálót, közösen osztoznának a 30 próbálkozáson; a belső nevet ezért IPv4-címre érdemes feloldani.
- A webkiszolgáló naplójába a kérés törzse és a sütik nem kerülhetnek.

Példa nginxhez (a neveket és az útvonalakat ki kell tölteni):

```nginx
server {
    listen 80;
    server_name raktar.example;
    return 301 https://$server_name$request_uri;
}

server {
    listen 443 ssl;
    server_name raktar.example;
    ssl_certificate     /etc/ssl/raktar.crt;
    ssl_certificate_key /etc/ssl/raktar.key;
    root /srv/ga_app/public;
    client_max_body_size 1m;

    location / { try_files $uri /index.php$is_args$args; }
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root/index.php;
        fastcgi_pass unix:/run/php/php-fpm.sock;
    }
    location ~ \.php$ { return 404; }
    location /assets/ { add_header X-Content-Type-Options nosniff always; }
}
```

Fejlesztéshez elég a `php -S localhost:8000 -t public`: a böngészők többsége a `localhost` címen HTTP-n is elfogadja a `Secure` sütit.

| Felhasználó | Használja | Jog |
|---|---|---|
| `ga_app_migrator` | `bin/migrate.php` | Séma- és adatmódosítás az adatbázisban |
| `ga_app_app` | web, cron | Táblánként megadott jogok; a naplókon csak `SELECT` és `INSERT`; a `users` táblán az `UPDATE` oszlopszintű, a felhasználónév nem írható át |

## Migrációk

- Egy fájl pontosan egy SQL-utasítás. A DDL implicit commitot végez, ezért több utasítás félig lefuthatna; egyetlen utasítást a szerver vagy teljesen végrehajt, vagy sehogy. Több utasítást a futtató elutasít.
- A `schema_migrations` tárolja a sorszámot, a tartalom SHA-256 lenyomatát és az állapotot.
- A futtató megáll, ha egy lefuttatott fájl megváltozott vagy hiányzik, ha egy új fájl sorszáma kisebb az utolsónál, vagy ha már fut egy másik migráció.
- Szerverhiba után az adatbázis változatlan: a fájl javítható és újra futtatható. Ha a meglévő adat sért egy új szabályt, a fájl `-- Hiba esetén:` megjegyzése „Lehetséges ok” néven a hibaüzenetben is megjelenik.
- Ha a folyamat vagy a kapcsolat futás közben megszakad, a bejegyzés `RUNNING` marad, és a futtató nem lép tovább. A kezelő megnézi, hogy az utasítás hatása megvan-e, majd lezárja:

```bash
php bin/migrate.php status
php bin/migrate.php resolve 0014 applied   # a hatása megvan
php bin/migrate.php resolve 0014 pending   # nincs meg, fusson újra
```

**Átállás a kollinkénti kipakolásra (0054–0058).** Az átvételi zónában ezentúl készlet nem állhat. A migrációk adatot nem törölnek és nem írnak át; ha a régi folyamatból nyitott tétel maradt, az első érintett fájl érthető hibával megáll.

**Mind a négy ellenőrzést az első új migráció (0054) ELŐTT kell elvégezni.** A fájlok külön véglegesülnek: ha például csak a 0055 áll meg, a 0054 már életben van, és a korábbi programváltozat az átvételi helyre nem tud könyvelni, tehát a nyitott tételt sem lehet vele biztonsággal lezárni. A korábbi programváltozattal:

1. a jelzésből indult nyitott áthelyezéseket igazolni kell;
2. a nyitott „nem fér el” jelzéseket rendezni (és a belőlük induló áthelyezést igazolni) vagy visszavonni kell;
3. a `RECEIVING` helyen álló készletet be kell tárolni, vagy az átvételét nullára javítani;
4. ha egy üres `RECEIVING` helynek mégis van tulajdonosa, a `locations` és a `stock` eltérését ki kell vizsgálni.

Ezután a program és a cron-folyamatok leállítása, majd ez a lekérdezés. Csak akkor indítható a migráció, ha mind a négy érték nulla:

```sql
SELECT
    (SELECT COUNT(*) FROM transfer_tasks
     WHERE no_fit_report_id IS NOT NULL AND status IN ('PENDING', 'IN_PROGRESS')) AS open_report_transfers,
    (SELECT COUNT(*) FROM no_fit_reports WHERE status = 'OPEN') AS open_reports,
    (SELECT COUNT(*) FROM stock WHERE location_type = 'RECEIVING') AS receiving_stock,
    (SELECT COUNT(*) FROM locations WHERE type = 'RECEIVING' AND owner_id IS NOT NULL) AS owned_receiving_locations;
```

A régi mozgások, jelzések és feladatok előzményként megmaradnak. A már megérkezett kollik `ARRIVED` állapotúak maradnak, ismeretlen zónával; folyamatban lévő avizónál a befejezéshez készre kell jelenteni őket. A már befejezett avizó régi kollija nem akadály, és csak az avizó visszaadása után vár újra kipakolásra.

## Táblák

| Tábla | Tartalom | Megjegyzés |
|---|---|---|
| `owners` | Készlettulajdonosok | |
| `users`, `roles`, `permissions` | Felhasználók, szerepkörök, jogosultságok | A két utóbbi csak migrációval változik |
| `login_attempts` | Hibás belépések számlálója a név és a hálózati cím kulcsolt lenyomata szerint | A régi sorok maguktól törlődnek |
| `role_permissions`, `user_roles`, `user_owners` | Hozzárendelések | A `user_owners` adja a tulajdonosi szűrőt |
| `items` | Cikkek | Cikkszám és vonalkód tulajdonosonként egyedi |
| `locations` | Tárhelyek | `owner_id`: aktuális tulajdonos, üres helynél `NULL` |
| `location_assignments` | Cikk és standard hely kapcsolata | Csak `STORAGE` helyre |
| `stock` | Aktuális készlet | Csak a `StockMovementService` írja |
| `processed_requests` | Feldolgozott kérések és válaszuk | Idempotencia |
| `stock_operations` | Készletművelet: típus, mennyiség, ok, hivatkozás, felhasználó, idő | Csak bővíthető |
| `stock_movements` | A művelet előjeles sorai helyenként | Csak bővíthető |
| `no_fit_reports` | „Nem fér el” jelzések | A `package_id` a kolli, amelyben a maradék vár; a `receiving_location_id` csak az átállás előtti jelzések előzménye |
| `transfer_tasks` | Teljes áthelyezés, zárolás, feloldás | A `putaway_operation_id` és az `outstanding_*` oszlopok csak az átállás előtti, lezárt feladatok előzménye |
| `count_requests` | Leltárkérések | A leltármodul bővíti |
| `audit_log` | Műveleti napló | Csak bővíthető |

Fájlcsatornák és beérkeztetés:

| Tábla | Tartalom | Megjegyzés |
|---|---|---|
| `interface_channels` | Fájlcsatornák beállítása | Titok nincs benne, csak a `config/local.php` kulcsának neve |
| `interface_channel_owners` | A csatorna tulajdonosai és beszállító-azonosítójuk | Az `external_code` adja a kolli tulajdonosát |
| `interface_remote_files` | Távoli fájl legutóbb látott mérete és ideje | A „stabil méret” módszerhez; kitöltött `sha256` esetén a fájl már átvett, csak az eltávolítása van hátra |
| `inbound_files`, `inbound_file_errors` | Letöltött fájlok és hibáik | SHA-256 szerint egyedi; a hibák csak bővíthetők |
| `inbound_shipments` | Kamionok | Nincs tulajdonosa, mert közös lehet |
| `inbound_notices` | Avizó: egy kamion egy tulajdonosra eső része | Ezen van az állapot; az `original_notice_id` a korábban lezárt vagy visszavont avizóra mutat |
| `inbound_invoices`, `inbound_packages`, `inbound_lines` | Számlák, kollik, tételek | A kolli útja `EXPECTED → ARRIVED → DONE`; a `zone_location_id` az átvételi zónája |
| `inbound_receipts` | Betárolás a kolliból: egy cikk, egy `RECEIPT` művelet a végleges helyen | |
| `inbound_receipt_lines` | Az átvett darabok elosztása a tételek között | Csak bővíthető |
| `inbound_unknown_goods` | Ismeretlen áru jelzése | |
| `outbox_messages` | Kimenő fájlok | A tranzakció írja, külön folyamat küldi |

```mermaid
erDiagram
    owners ||--o{ items : "birtokolja"
    owners |o--o{ locations : "aktuális tulajdonos"
    items ||--o| location_assignments : "standard helye"
    locations ||--o| location_assignments : "cikke"
    items ||--o{ stock : ""
    locations ||--o{ stock : ""
    processed_requests ||--o{ stock_operations : "elindítja"
    items ||--o{ stock_operations : ""
    stock_operations ||--|{ stock_movements : "1 vagy 2 sor"
    stock_operations |o--o| stock_operations : "visszakönyveli"
    locations ||--o{ stock_movements : ""
    items ||--o{ no_fit_reports : ""
    locations ||--o{ no_fit_reports : "standard hely"
    items ||--o{ transfer_tasks : ""
    locations ||--o{ transfer_tasks : "forrás, cél"
    no_fit_reports |o--o{ transfer_tasks : "kiváltja"
    transfer_tasks |o--o{ count_requests : "eltérés"
    items ||--o{ count_requests : ""
    locations ||--o{ count_requests : ""
    users ||--o{ user_roles : ""
    roles ||--o{ user_roles : ""
    roles ||--o{ role_permissions : ""
    permissions ||--o{ role_permissions : ""
    users ||--o{ user_owners : ""
    owners ||--o{ user_owners : ""
    users ||--o{ processed_requests : ""
    users |o--o{ audit_log : ""
    owners |o--o{ audit_log : ""
```

```mermaid
erDiagram
    interface_channels ||--o{ interface_channel_owners : ""
    owners ||--o{ interface_channel_owners : ""
    interface_channels ||--o{ inbound_files : ""
    inbound_files ||--o{ inbound_file_errors : ""
    inbound_files |o--o{ inbound_shipments : ""
    inbound_shipments ||--|{ inbound_notices : "tulajdonosonként"
    inbound_notices |o--o{ inbound_notices : "eredeti avizója"
    owners ||--o{ inbound_notices : ""
    inbound_notices ||--o{ inbound_invoices : ""
    inbound_notices ||--o{ inbound_packages : ""
    inbound_invoices |o--o{ inbound_packages : ""
    inbound_packages ||--o{ inbound_lines : ""
    locations |o--o{ inbound_packages : "átvételi zónája"
    inbound_packages |o--o{ no_fit_reports : "a maradék benne vár"
    items ||--o{ inbound_lines : ""
    inbound_packages ||--o{ inbound_receipts : ""
    stock_operations ||--o| inbound_receipts : "RECEIPT"
    stock_operations |o--o| inbound_receipts : "REVERSAL"
    inbound_receipts ||--|{ inbound_receipt_lines : "elosztás"
    inbound_lines ||--o{ inbound_receipt_lines : ""
    inbound_receipts |o--o| count_requests : "téves átvétel"
    inbound_notices ||--o{ inbound_unknown_goods : ""
    owners ||--o{ outbox_messages : ""
    interface_channel_owners |o--o{ outbox_messages : ""
```

A többi `users` hivatkozás (létrehozó, végrehajtó, lezáró) az áttekinthetőség miatt nem szerepel.

## Tervezési döntések

**Művelet és mozgássor.** A közös adatok a `stock_operations` táblában vannak, ennek `id`-je a közös műveletazonosító. A mozgássor összetett idegen kulccsal kötődik hozzá, ezért tulajdonosa, cikke, típusa és abszolút mennyisége nem térhet el a műveletétől. Irányonként egy sor lehet. A felhasználó, az idő és a `request_id` összekapcsolással olvasható.

**Egyetlen egyedi készletkulcs.** A `stock` táblára nem kerülhet további egyedi kulcs, például „helyenként egy sor”. Az `INSERT … ON DUPLICATE KEY UPDATE` bármelyik egyedi kulcs ütközésére frissít, ezért egy második kulcs hibaüzenet helyett más cikk sorához adná a mennyiséget. Az egy cikk – egy hely szabályt a `location_assignments` két egyedi kulcsa védi.

**Idegen kulcsok és a 3.4 sorrendje.** Az igazolásban az összerendelés előbb vált át, mint a készlet, a forráshely pedig a feladat lezárása előtt veszíti el a tulajdonosát. Ezért nincs idegen kulcs a készlettől az összerendelésre, és a feladat helyeinek tulajdonosát sem ellenőrzi idegen kulcs.

**Nyitott feladatok.** Az `open_*` generált oszlopok lezárt feladatnál `NULL` értékűek, így az egyediség és a helytípus rögzítése csak a nyitott feladatra érvényes.

**HU bevezetése.** A `hu_key` generált oszlop üres HU-nál 0, ezért a készletkulcs most is egyedi. Addig a `ck_stock_no_hu` és a `ck_stock_movements_no_hu` tiltja a kitöltést. A HU-modul migrációi ezt a két feltételt törlik, és `(owner_id, handling_unit_id)` idegen kulcsot adnak hozzá; a készletkulcs és a meglévő adat nem változik.

**Idempotencia.** A `processed_requests` sora a tranzakció első utasítása, a `response` a véglegesítés előtt kerül bele. Párhuzamos ismétlés az egyedi kulcson vár, majd 1062-es hibát kap: ekkor `ROLLBACK` után kell kiolvasni az eredeti választ. Eltérő `request_hash`, `action` vagy `user_id` esetén a kérés hibás, nem ismétlés. A függő kérés visszavonása ugyanezt a kulcsot foglalja le `request.cancel` művelettel, ezért az utána megérkező eredeti kérés már nem könyvelhet.

**Átvétel és elosztás.** Ha egy cikk a kolliban több beszerzési tétellel szerepel, a dolgozó egyszer igazol, és egy készletművelet készül. A darabok tételekre bontását az `inbound_receipt_lines` tárolja, ezért a mozgásnapló a kollira hivatkozik, nem a tételre.

**Avizó és kamion.** A kamion több tulajdonosé is lehet, ezért az állapot, a lezárás és minden további adat a tulajdonoshoz kötött avizón van. A `shipment_number` az avizón ismétlődik, hogy tulajdonosonként egyedi lehessen; az eltérést összetett idegen kulcs zárja ki.

**Eredeti avizó.** Egy lezárt vagy visszavont szállítmány később érkező áruja kézi avizóval vehető át. A számla az eredeti avizón foglalt marad, ezért a kézi avizó nem ismételheti meg: az `original_notice_id` hivatkozik rá, és a visszajelzés ezen át találja meg a számlaszámot. Az összetett idegen kulcs miatt csak ugyanannak a tulajdonosnak az avizója lehet.

**Feloldás új helyre.** Standard hely nélküli cikk feloldásánál az `unblock_to_new_part` értéke 1, ekkor a nyitott feladat célja `NEW_PART` típusú.

**Rendezés.** A cikkszám, a tulajdonoskód és a felhasználónév kis- és nagybetűre nem, ékezetre érzékeny. A vonalkód pontos egyezést kíván. Az időpontok UTC-ben vannak.

## Mit véd az adatbázis

| Szabály | Eszköz |
|---|---|
| Készlet és összerendelés csak saját cikkre és saját helyre | `(owner_id, item_id)` és `(location_id, owner_id, location_type)` idegen kulcs |
| Egy cikknek egy standard helye, egy helynek egy cikke van | Két egyedi kulcs a `location_assignments` táblán |
| Összerendelés csak `STORAGE` helyre | Állandó `location_type` az idegen kulcsban |
| Nincs negatív készlet és túlfoglalás | `ck_stock_quantity`, `ck_stock_reserved` |
| Átvételi zónában nem áll készlet, és a zónának nincs tulajdonosa | `ck_stock_no_receiving`, `ck_locations_receiving_has_no_owner` |
| Kipakolásra váró kolli zónája `RECEIVING` típusú; várt kollinak nincs zónája | `fk_inbound_packages_zone_type`, `ck_inbound_packages_arrived` |
| Kész kolli készre jelentője és ideje kitöltött | `ck_inbound_packages_done` |
| Nyitott jelzésnek van kollija, ugyanattól a tulajdonostól | `ck_no_fit_reports_package`, `fk_no_fit_reports_package` |
| `STORAGE` és `NEW_PART` helyen csak `AVAILABLE`, `BLOCKED` helyen soha | `ck_stock_status_by_type` |
| Egyedi készletkulcs üres HU mellett is | `uq_stock_key` |
| Hely típusa és tulajdonosa nem változik, amíg készlet vagy összerendelés köti | Idegen kulcs a típussal és a tulajdonossal |
| Inaktív helynek nincs tulajdonosa, így készlete sem | `ck_locations_inactive_has_no_owner` |
| Cikkenként egy nyitott jelzés és egy nyitott teljes áthelyezés, célhelyenként egy nyitott teljes áthelyezés | Egyedi kulcs generált oszlopon |
| Nyitott feladat célhelyének típusa megfelelő és rögzített; `FULL` és `UNBLOCK` esetén a forrásé is | `open_*_type` az idegen kulcsban |
| A mozgás két sora azonos nagyságú és ellentétes; egy művelet egyszer könyvelhető vissza, azonos mennyiséggel | Összetett idegen kulcsok, egyedi kulcsok |
| Selejtezéshez indok kell | `ck_stock_operations_scrap_reason` |
| Egy `request_id` egyszer könyvelhető | `uq_processed_requests_request_id` |
| Azonos tartalmú fájl nem dolgozható fel kétszer | `uq_inbound_files_sha256` |
| Számla és szállítmányazonosító tulajdonosonként egyszer kerülhet be | `uq_inbound_invoices_number`, `uq_inbound_notices_owner_number` |
| Kolli, tétel és átvétel nem keveredhet tulajdonosok között | Összetett idegen kulcsok az `owner_id`-val |
| Az átvétel mennyisége és cikke egyezik a készletműveletével | `fk_inbound_receipts_operation`, `fk_inbound_receipts_reversal` |
| A cikk méretei együtt kitöltöttek vagy együtt üresek | `ck_items_dimensions` |
| SFTP-csatorna kiszolgálókulccsal, titkosítatlan FTP soha | `ck_interface_channels_host_key`, `ck_interface_channels_transport` |
| A jelszó lejárata pontosan ideiglenes jelszónál kitöltött | `ck_users_password_expiry` |
| Lenyomatonként egy belépési számláló | `uq_login_attempts_key` |
| A naplók nem módosíthatók | Táblaszintű jogok |

## Mit véd csak a service

Ezekre teszt kell, mert hibás kód esetén az adatbázis nem jelez:

1. A készlet egyenlő a mozgások összegével, és a két helyet érintő művelet mindkét sora elkészül.
2. `STORAGE` helyen csak az oda rendelt cikk készlete állhat.
3. A `reserved_quantity` egyenlő a rendelési foglalások és a nyitott zárolási, feloldási feladatok összegével; foglalni csak standard helyen lehet.
4. A lefoglalt célhelyre (`target_location_id`, `previous_target_location_id`) más nem tárolható be, és más feladat sem használhatja.
5. A feladat és a jelzés helyei a tulajdonoshoz tartoznak vagy szabadok; a zárolás forrása `STORAGE` vagy `NEW_PART`.
6. Kolli csak `ACTIVE` átvételi zónába rakható le, és a zónája új átvételnél mindig kitöltött; az adatbázis az átállás előtti kollik miatt üresen is elfogadja.
7. A `locations.owner_id` értéke `NULL` lesz, amikor a hely kiürül és nincs összerendelése.
8. A teljes áthelyezés mennyisége a teljes készlet, és a forráshely mennyisége közben nem változik.
9. A tárhely, a cikk és a tulajdonos állapotának hatása: `LOCKED`, `COUNTING`, `INACTIVE`, `PHASING_OUT`, `DISCONTINUED`, valamint az inaktiválás feltételei nyitott feladat esetén.
10. Az állapotátmenetek sorrendje, például hogy lezárt feladat nem nyílik újra.
11. A mozgástípushoz tartozó helytípusok (spec 4.3), és hogy a visszakönyvelés az eredeti helyeket fordítja meg.
12. Az összerendelés felbontásának feltételei (spec 3.6).
13. Jogosultság, zárolási sorrend, és hogy a `response` a véglegesítés előtt kitöltődik.
14. Nyitott „nem fér el” jelzés mellett a cikk további mozgásai tiltottak (spec 3.3).
15. A cikkszám nagybetűssé alakítása; az adatbázis a kisbetűs alakot is elfogadja, de azonosnak tekinti.

16. Az elosztás összege egyenlő az átvétel mennyiségével, a tétel mennyiségei pedig az érvényes átvételek elosztásából adódnak.
17. Egy cikk egy kolliban vagy csak avizált, vagy csak nem avizált tétellel szerepel; készletre csak `ARRIVED` kolliból vehető, és a kolli nyitott jelzéssel vagy abból indult áthelyezéssel nem lehet `DONE`.
18. A tételérték csak `inbound.view_value` joggal kerülhet válaszba.
19. `NEW_PART` helyen álló készlet nem foglalható rendelésre, és csak standard hely nélküli cikk kerülhet oda.
20. A visszakönyvelő művelet az átvétel saját műveletét fordítja vissza.
21. A kolliazonosító a teljes szállítmányon egyedi; az adatbázis csak avizónként védi.
22. Lezárt (`CLOSED`) avizóhoz pontosan egy `outbox_messages` sor tartozik, más állapotúhoz egy sem.
23. Az avizó, a kolli, az átvétel és a kimenő sor állapotátmenetei (`spec-02`, 4. szakasz).
24. Mindig marad aktív admin; `owner_user` más szerepkörrel nem vonható össze; `owner_user` és `purchaser` mellett van tulajdonos.
25. A `security_version` nő, amikor a jelszó, a szerepkör, a tulajdonos vagy az állapot változik; a `row_version`, amikor az admin módosít. A felhasználónév kisbetűs, ékezet nélküli.

26. `NEW_PART` és `BLOCKED` helyen egyszerre egyetlen cikk állhat, bármelyik ott engedett állapotban (`spec-01`, 4.1). Foglal az a nyitott feladat is, amelynek a hely a forrása vagy a célja.

Az 1., a 2. és a 26. pont egyeztető lekérdezései; mindegyiknek üres eredményt kell adnia:

```sql
SELECT owner_id, item_id, location_id, hu_key, stock_status, SUM(quantity) AS difference
FROM (
    SELECT owner_id, item_id, location_id, hu_key, stock_status, quantity FROM stock
    UNION ALL
    SELECT owner_id, item_id, location_id, COALESCE(handling_unit_id, 0), stock_status, -quantity
    FROM stock_movements
) AS u
GROUP BY owner_id, item_id, location_id, hu_key, stock_status
HAVING difference <> 0;

SELECT s.id
FROM stock s
LEFT JOIN location_assignments a
       ON a.owner_id = s.owner_id AND a.item_id = s.item_id AND a.location_id = s.location_id
WHERE s.location_type = 'STORAGE' AND a.id IS NULL;

SELECT location_id, COUNT(DISTINCT item_id) AS item_count
FROM stock
WHERE location_type IN ('NEW_PART', 'BLOCKED') AND quantity > 0
GROUP BY location_id
HAVING item_count > 1;
```

**Miért nem az adatbázis védi a 26. pontot.** Egyedi kulcs a `stock` táblán nem jó: egy cikknek több állapotú sora állhat egy helyen, és az `ON DUPLICATE KEY UPDATE` egy második egyedi kulcs ütközésekor más cikk sorát növelné. Összetett idegen kulcshoz a hely aktuális cikkét a `locations` táblában is vezetni kellene, a `PACKING` és a `SHIPPING` hely kivételével; a nyitott feladat miatti foglaltságot ez sem fedné le, és a szabály bevezetése előtt vegyesen feltöltött hely miatt a migráció megállna. A védelem ezért a `StockRules::assertUnassignedTarget()`, a tárhelysor zárolása után. A `stock` táblát egyetlen szolgáltatás írja, és minden írója zárolja a tárhelyet, így két egyidejű kérés közül a második már az első eredményét látja.

A korábban vegyesen feltöltött helyre új áru nem könyvelhető, amíg csak egy cikk nem marad rajta; a rajta álló áru elvihető és az átvétele javítható.

## A készletmozgató szolgáltatás működése

Belépési pont: `App\Domain\Stock\StockServices::create()`; a műveletek a `StockMovementService` nyilvános metódusai.

**Tranzakció és zárolás.** A tranzakciók `READ COMMITTED` szinten futnak, ezért a zárolás utáni olvasás nem lát elavult pillanatképet, és az üres találatú zároló olvasás nem hagy részárat. A kölcsönös kizárást két sor adja: a tárhelyé és a cikké. Aki készletet, feladatot, jelzést vagy összerendelést ír, mindkettőt zárolja, a kötelező sorrendben. Új modulnak is ezt kell követnie; a sorrendet a `StockLocks` valósítja meg. Tranzakciót egymásba ágyazni nem lehet.

**Újrapróbálás.** Az 1213-as és 1205-ös hiba, valamint a zárra várás közben elavult előzetes olvasás a teljes tranzakciót ismétli, összesen legfeljebb három próbálkozással; utána `BUSY_TRY_AGAIN` a válasz. A zárra várás korlátja próbálkozásonként 5 másodperc.

**Két egyidejű kérés azonos `request_id`-val.** A második az egyedi kulcson megvárja az elsőt. Ha az első véglegesít, a második az ő eredményét adja vissza, könyvelés nélkül. Ha az első visszagördül, a második hajtódik végre. Eltérő felhasználó, művelet vagy tartalom esetén `REQUEST_ID_REUSED` a válasz. Hibával végződő kérés nem foglal azonosítót.

**Még hiányzó modulok.** A szedés, a rendelés, az avizó és a leltár állapotát a `Stock\Gateway` interfészei kérdezik le. A beérkeztetését az `Inbound\ReceiptGateway` valósítja meg; a `StockServices::create()` hívásakor az `InboundServices::stockGateway()` eredményét kell átadni. A többit az `AbsentModules` helyettesíti: szerinte ilyen nincs, ezért egyik sem akadály; ahol viszont a rendelésnek könyvelnie kellene, ott kivételt dob. A modulok elkészültéig emiatt:

- a foglalás és a feloldása kivétellel visszagördül, mert nincs rendelés, amely számon tartaná;
- a kivezetés és a felbontás csak a készletet, a jelzéseket, a feladatokat, a nyitott avizókat és a standard hely `COUNTING` állapotát vizsgálja;
- az áthelyezés indítása nem talál megkezdett szedést.

**Betárolás a kolliból és javítása.** A `receive()` bemenete a kolli, a szkennelt cikkkód, a végleges hely, a darabszám, az állapot és a többlet megerősítése. A tulajdonost a kolliból, az avizált jelleget a tételekből olvassa a szerver. A célhely típusa a zárolás után, az összerendelésből és az áru állapotából dől el: ép áru a standard helyre, ennek hiányában `NEW_PART` helyre, sérült és visszatartott áru `BLOCKED` helyre kerül. A mozgás hivatkozása `INBOUND_PACKAGE`. A `correctReceipt()` egy tranzakcióban `RECEIPT` +m és `REVERSAL` −n műveletet könyvel; ha a különbség nincs szabadon a könyvelés helyén, könyvelés nélkül `RECEIPT_ERROR` leltárkérést ír. Mindkettő a készletművelet tranzakciójában lépteti az átvételt és a tételeket.

**Foglalás jogosultsága.** A `stock.reserve` szándékosan nincs a `permissions` táblában, így szerepkörhöz nem rendelhető: készletet csak az automatikus rendelésfeldolgozás foglalhat.

## Belépés és felhasználókezelés

Belépési pont: `UserServices::create()`, a webé `HttpServices::create()`. A végpontok leírása: `docs/api.md`.

**Belépés.** Három külön lépés: a próbálkozás elszámolása (tranzakció), a jelszó ellenőrzése (tranzakció és zár nélkül), majd a siker vagy a hiba könyvelése (tranzakció). A siker előtt a rendszer a zárolt felhasználósorban újra megnézi, hogy a jelszó és az állapot nem változott-e. Ha a beállított `password_cost` nagyobb a tárolt lenyomaténál, a siker ugyanitt az erősebb lenyomatot is elmenti; a változatszám nem nő, a munkamenetek megmaradnak. Ha a folyamat az ellenőrzés közben megszakad, a próbálkozás hibásnak számít.

**Számláló.** A név és a cím HMAC-SHA-256 lenyomattal szerepel; a kulcs az alkalmazás adatbázis-jelszavából származik, ezért annak cseréje a számlálókat is nullázza, üres jelszóval pedig a webalkalmazás és a `bin/create-admin.php` nem indul. A névnél a hibák száma, a címnél az utolsó 15 perc hibáinak ideje tárolt. IPv6-nál a számlálás egysége az első 64 bit, a naplóban viszont a teljes cím áll. A siker a név sorát törli, a címből viszont csak a saját próbálkozását veszi vissza.

**Munkamenet.** Fájl a `storage/sessions` mappában, `0600` joggal; a neve az azonosító SHA-256 lenyomata. Tartalma: felhasználó, biztonsági változatszám, felület, a belépés és az utolsó tevékenység ideje. A fájl csak az olvasás és az írás pillanatára zárolt. Több webkiszolgálóhoz közös tároló kellene.

**Zárolás.** A sorrend: `users` sorok növekvő `id` szerint, utána `login_attempts` a lenyomat szerint. A felhasználókezelés minden művelete a kérő, a módosított és az összes aktív admin sorát zárolja, ezért ezek egymás után futnak. A kérő állapotát és változatszámát a zárolás után újra ellenőrzi.

**Napló.** `auth.login`, `auth.login_failed`, `auth.lock`, `auth.address_lock`, `auth.logout`, `auth.password_change`, `auth.password_change_failed`, `user.create`, `user.update`, `user.change_status`, `user.issue_password`, `user.unlock`. Sikertelen kísérletnél a `user_id` üres, az `entity_id` a megcélzott fiók; ismeretlen névnél az is üres. Az `auth.address_lock` annál a próbálkozásnál készül, amelyik a cím korlátját betölti, `entity_id` nélkül. A zárolás miatt elutasított kérés nem naplózott.

## A beérkeztetés műveletei

Belépési pont: `InboundServices::create()`. A `receiving` a raktári dolgozó műveletei (kolli átvétele és visszavonása, készre jelentése és újranyitása, ismeretlen áru jelzése, átvétel befejezése), a `notices` a jogosulté (kézi szállítmány, kolli és tétel felvétele, lezárás, visszaadás, visszavonás), az `overview` a lekérdezések. Minden írás `request_id`-t kap, és ugyanúgy ismételhető, mint a készletműveletek.

**Zárolás.** A sorrend folytatása: … → cikk → tulajdonos → avizó → kolli → tétel, mindegyik növekvő `id` szerint. Az avizó, majd a kolli sora állítja sorba az átvételt, a betárolást, a kolli készre jelentését és újranyitását, a javítást és a lezárást, ezért kész kollira egyidejű kérés sem könyvelhet. Ami a cikkre új tételt vesz fel, előbb a cikket zárolja, ezért a kivezetéssel nem keresztezheti egymást.

**Mennyiségek.** Az `inbound_lines.received_quantity` a könyvelt darab, a `count_pending_quantity` ebből a leltárra váró tévedés. A többlet vizsgálata, az elosztás, a haladás és a visszajelzés a kettő különbségével számol. A sérült és visszatartott darabból a tévedést a `CountPendingParts` vonja le, a felületen és a visszajelzésben azonosan.

**Egyezés.** Az avizó megjegyzés nélkül csak akkor zárul le, ha nincs nem avizált tétele, minden avizált tétele pontosan, ép áruként érkezett, nincs leltárra váró javítás, és minden kolliból tároltak be árut. Az átvétel csak akkor fejezhető be, ha minden megérkezett kolli `DONE`; a várt kolli hiány. A befejezés és az eltérések listája ugyanazt a feltételt használja (`ReceiptRepository::LINE_DIFFERS`, `PACKAGE_WITHOUT_STOCK`).

**Lekérdezések.** A tulajdonosi szűrő az `Actor`-ból származik. Korlátozott felhasználó a közös szállítmányból és fájlból csak a saját avizóit, tételeit és hibasorait kapja, az elvetés indokát nem. A lezárás megjegyzése (`closing_note`) sem szerepel a válaszában. A `value_amount` és a `value_currency` kulcs `inbound.view_value` jog nélkül hiányzik a válaszból.

**Ismert korlátok.**

- Javításkor csak a javított átvétel elosztása számolódik újra. Ha ugyanarra a cikkre később másik átvétel is készült, a hiány nem feltétlenül az utolsó tételen jelenik meg; kollinként és cikkenként az összeg helyes.
- Ha az eredeti avizónak több számlája van, a rá hivatkozó kézi avizó visszajelzésében a számlaszám üres.
- **Megszakadt küldés és csatornacsere:** ha a küldés a feltöltés után, a nyugtázás előtt szakad meg, és közben a tulajdonos csatornáját lecserélik, ugyanaz a visszajelzés az új kiszolgálóra is kimegy, azonos néven és tartalommal.
- **Kétértelmű kód:** a kolliból való betárolás a kollin belül, a többi készletművelet a tulajdonos teljes cikktörzsében oldja fel a kódot. Ha egy cikk vonalkódja egy másik cikk cikkszáma, az utóbbi a kolliból betárolható, de a törzsadat javításáig nem jelölhető ki a helye, és a `NEW_PART` helyen maradt darabjai sem tárolhatók be (`ITEM_AMBIGUOUS`).

## A kimenő fájlok küldése

Belépési pont: `php bin/send-outbox.php` cronból, saját `GET_LOCK` zárral. Kilépési kód: 0 minden esedékes küldés sikerült, 1 legalább egy küldés vagy csatorna hibára futott, 2 nem indult el, 3 már fut egy példány.

**Sor létrehozása.** Az avizó lezárása ugyanabban a tranzakcióban ír `outbox_messages` sort, kész tartalommal és állandó fájlnévvel (`receipt-<avizó>-<lezárás>.csv`). A csatorna a tulajdonos legkisebb azonosítójú aktív `RECEIPT_FEEDBACK` csatornája. Ha még nincs ilyen, a sor csatorna nélkül vár, és a beállítás utáni futás rendeli hozzá.

**Küldés.** A sor `SENDING` állapota és a próbálkozás száma véglegesül, mielőtt a feltöltés elindul; az eredmény külön tranzakció. A feltöltés `.part` végű ideiglenes néven történik, majd a korábbi azonos nevű fájl törlése után átnevezéssel. A megszakadt `SENDING` sort a következő futás sikertelen próbálkozásként várakozásba teszi, és később ugyanazon a néven küldi újra.

**Hibák.** A várakozás `outbox_retry_seconds` (60 mp), és minden próbálkozás után kétszereződik `outbox_max_retry_seconds` (6 óra) értékig. `outbox_max_attempts` (10) próbálkozás után a sor `FAILED`; `interface.manage` joggal újraindítható, teljes próbálkozási kerettel. A csatorna hibája a csatorna többi sorát próbálkozás nélkül hagyja a következő futásra, egy fájl hibája a többit nem érinti. Az inaktivált csatorna várakozó sora, az újraindított is, a tulajdonos aktív csatornájára kerül; ha nincs ilyen, vár. Új küldés csak akkor indul, ha a csatorna időkeretéből legalább 30 másodperc (rövid keretnél a fele) hátravan.

## A bejövő fájlok feldolgozása

Belépési pont: `php bin/import.php` cronból, illetve `App\Domain\Inbound\InboundServices::create()`. Egyszerre egy példány fut, ezt `GET_LOCK` zár biztosítja; a zár a folyamat megszakadásakor magától felszabadul. Kilépési kód: 0 lefutott (tartalmilag hibás fájl is lehetett), 1 technikai hiba egy csatornánál vagy fájlnál, 2 nem indult el, 3 már fut egy példány.

**Egy futás lépései.** Helyreállítás → a várakozó (`RECEIVED`) fájlok feldolgozása → csatornánként letöltés, majd a letöltött fájlok feldolgozása. Egy fájl futásonként egyszer kerül sorra, a korábban megszakadtak a végén. Egy csatorna vagy fájl hibája a többit nem állítja meg; a technikai hiba a `storage/logs` naplóba kerül, a tartalmi hiba az `inbound_file_errors` táblába.

**Az adatbázis az irányadó, a mappa követi.** Az avizó és a fájl `PROCESSED` állapota egy tranzakcióban véglegesül, a fájl csak utána kerül az `archive` mappába. Megszakadás után a következő futás a `PROCESSING` fájlt újra sorba állítja, a már lezárt fájlnál csak az áthelyezést pótolja. Öt megszakadt próbálkozás után a fájl `FAILED`, `PROCESSING_INTERRUPTED` hibával; az admin újraindíthatja, és ekkor új keretet kap. Az el nem érhető tároló is megszakadásnak számít, a zárolási ütközés nem. Hálózati és fájlművelet tranzakció közben nem fut.

**Zárolás.** Az elfogadás a fájl összes cikkét zárolja növekvő `id` sorrendben, utána olvassa a tulajdonosok és a cikkek állapotát. A kivezetés ugyanezt a cikksort zárolja, ezért kivezetett cikkre egyik sorrendben sem marad nyitott avizó. Két párhuzamos fájl azonos számláját vagy szállítmányát végső soron az egyedi kulcs szűri ki; az ütközés `INVOICE_DUPLICATE` vagy `SHIPMENT_DUPLICATE` hibaként jelenik meg. Tartós zárolási ütközésnél a fájl hiba nélkül vár a következő futásra.

**Távoli fájl.** Csak a nyilvántartásba vétel után törlődik vagy kerül archív mappába, és csak akkor, ha a mérete és ideje közben nem változott. Ha a kiszolgáló ezeket nem közli, a fájl nem töltődik le, és technikai hiba készül. Ha az eltávolítás nem sikerül, a következő futások csak azt ismétlik; a fájl felülírása viszont új beküldésnek számít. Ismert korlát: ha a partner az eltávolításra váró fájlt ugyanazon a néven, azonos mérettel és másodpercre azonos idővel cseréli le, a csere nem ismerhető fel, és feldolgozás nélkül törlődik. A tárolt név generált; a partner fájlneve csak adatként szerepel.

**Korlátok.** Csatornánként és futásonként legfeljebb 200 fájl és 300 másodperc (`max_files_per_channel`, `max_seconds_per_channel`), a távoli listából legfeljebb 1 MB. A korlát elérése `WARNING` sor a naplóban, a maradék a következő futásban jön.

**Fájljogok.** A letöltött fájl és a napló `0600` joggal készül. Mappát az alkalmazás nem hoz létre: telepítéskor a `storage` mappát a futtató felhasználó tulajdonába kell adni, a csoport és mások jogai nélkül (`chmod -R go= storage`).

**Beállítás.** Mappák, korlátok és titkok: `config/config.php` `storage_root` és `interface` szakasza. A titok a `config/local.php` `interface.secrets` szakaszába kerül, a csatorna `secret_key` mezője csak a kulcs nevét tartalmazza. Az SFTP-csatorna `host_key_fingerprint` értéke az `ssh-keygen -l -E sha256` kimenete, `SHA256:` kezdettel.
