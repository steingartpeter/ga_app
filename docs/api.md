# HTTP-végpontok

Szerződés a háttér és a felület között. Az üzleti szabályok forrása a `docs/spec-03-bejelentkezes.md`; az útvonalak a `src/Http/Routes.php` fájlban vannak, mindegyik a hozzáférési szabályával.

## Közös szabályok

**Formátum.** Az `/api/` kezdetű címek JSON-t adnak, minden más HTML-oldalt. A kérés törzse JSON (`Content-Type: application/json`), legfeljebb 64 KB. Siker: `{"data": …}`. Hiba: `{"error": {"code": "…", "message": "…", "details": {…}}}`; a `message` magyar és megjeleníthető, a `details` elhagyható. Időpont (`…_at`, `…_until` nevű mező): UTC, `2026-12-27T08:15:00Z` alakban; a felület `Europe/Budapest` szerint jeleníti meg. Kizárólag dátum (például `departed_on`): `2026-12-27`, átszámítás nélkül. A mezők típusa szigorú: a `"5"` nem szám, az `1` nem logikai érték; elhagyható mezőnél a hiány és a `null` ugyanaz. Listaelem hibájánál a `details.field` a helyét is megadja, például `packages.0.package_number`. Megjelenítés csak `textContent`-tel, sablonban `e()`-vel.

**Munkamenet.** A `__Host-ga_session` sütit a böngésző kezeli, JavaScriptből nem olvasható. HTTPS kell.

**Várt felhasználó.** Minden bejelentkezett lapról induló `/api/` kérés, a háttérfrissítés is, `X-Expected-User` fejlécben küldi a lap felhasználójának azonosítóját (a `<body data-user-id>` értéke). Így a nyitva maradt lap nem kap adatot annak a nevében, aki közben ugyanabban a böngészőben belépett.

- Eltérésnél 409 `USER_CHANGED`: a lapot zárolni kell, az adatait eltávolítani, és csak az újratöltés segít. A válasz nem nevezi meg a másik felhasználót, és az ő munkamenetét nem hosszabbítja meg.
- Hiányzó vagy nem pozitív egész értéknél 422 `INVALID_INPUT`, `details.field`: `X-Expected-User`.
- Az ellenőrzés sorrendje: munkamenet (401) → várt felhasználó (409, 422) → CSRF → tevékenység feljegyzése → ideiglenes jelszó → jogosultság.
- Kivétel: a `GET /api/session` kérésben elhagyható, de ha szerepel, ott is számít. A nyilvános `POST /api/login` és a HTML-oldalak nem vizsgálják.
- Nem jogosultság: a jog és a tulajdonosi szűrő mindig a munkamenetből származik.

**CSRF.** Minden nem GET kéréshez `X-CSRF-Token` fejléc kell, a belépéshez is. A token forrása:

1. oldal betöltésekor a `<meta name="csrf-token">` elem;
2. a belépés és a jelszócsere válaszának `csrf_token` mezője, mert ilyenkor a token cserélődik. A régit azonnal le kell váltani vele.

**Lejárat.** Tétlenség után (iroda 30, mobil 60 perc), a belépés után 12 órával, vagy ha az admin a felhasználót módosította, a válasz 401 `UNAUTHENTICATED`. Teendő:

- irodai felület: átlépés a `/login?return=<az oldal útvonala>` címre;
- mobil felület: a képernyő elhagyása nélkül jelszó kérése, `POST /api/login` a meglévő tokennel (az a lejárat után is érvényes), a válasz új tokenjének átvétele, majd a függő kérés megismétlése. Ha közben a süti is elveszett, a válasz 403 `CSRF_INVALID`; ekkor a belépőoldal betöltése ad új sütit és tokent.

Mindkettőt a `public/assets/js/core/api.js` végzi: a képernyők csak a `request()` függvényét hívják. Mobilon a `startRelogin()` (`js/mobile/relogin.js`) kapcsolja be a helyben kért jelszót. Ha egy másik lapon történt újbóli belépés miatt a válasz 403 `CSRF_INVALID`, a modul a `GET /api/session` válaszából veszi át az új tokent, és a kérést csak akkor ismétli meg, ha a felhasználó ugyanaz. Eltérésnél, vagy ha a kiszolgáló válasza `USER_CHANGED`, a lap zárolódik: minden további `request()` azonnal `USER_CHANGED` hibát ad, és csak az újratöltés segít.

**Háttérfrissítés.** Az időzítővel induló automatikus lekérdezés `X-Background-Refresh: 1` fejlécet küldjön: így nem számít tevékenységnek, és nem tartja életben a munkamenetet.

**Ismétlés.** A készletmozgások és a beérkeztetés későbbi végpontjai `request_id` (UUID) mezőt kapnak. Ezt a felület a művelet indításakor egyszer állítja elő, és hálózati hiba, 401, 500 vagy 503 után változatlan tartalommal, ugyanazzal az azonosítóval küldi újra; így nem könyvelődik kétszer. A képernyők ezeket a végpontokat csak a `submitOnce()` függvénnyel (`js/core/pending.js`) hívják, nem közvetlenül a `request()`-tel: az állítja elő az azonosítót, menti a függő kérést, és kezeli az ismétlést. A függő kérés a `POST /api/requests/cancel` végponttal vonható vissza. Hiányzó vagy hibás alakú azonosító: 422 `INVALID_INPUT`, `details.field`: `request_id`. A belépés és a felhasználókezelés végpontjainak nincs `request_id`-ja, helyette:

- a módosítás `version` mezője miatt a már végrehajtott kérés ismétlése 409 `CONCURRENT_CHANGE`; az adatlap újratöltése megmutatja az eredményt;
- a felvétel ismétlése 409 `USERNAME_EXISTS`;
- ha az ideiglenes jelszót tartalmazó válasz elveszett, az adatlapról új jelszót kell kérni;
- a feloldás szabadon ismételhető.

### Bármely végpont hibái

| HTTP | Kód | Jelentés |
|---|---|---|
| 401 | `UNAUTHENTICATED` | Nincs vagy lejárt a munkamenet |
| 403 | `CSRF_INVALID` | Hiányzó vagy hibás token |
| 403 | `PASSWORD_CHANGE_REQUIRED` | Előbb az ideiglenes jelszót kell lecserélni; a jelszócsere oldalára kell lépni |
| 403 | `FORBIDDEN` | Nincs jogosultság |
| 404 | `NOT_FOUND` | Nincs ilyen cím |
| 405 | `METHOD_NOT_ALLOWED` | Más HTTP-mód kell, az `Allow` fejléc szerint |
| 409 | `USER_CHANGED` | A böngészőben közben másik felhasználó lépett be; semmi nem történt, a lapot újra kell tölteni. A `POST /api/login` nem adja |
| 413, 415 | `PAYLOAD_TOO_LARGE`, `UNSUPPORTED_MEDIA_TYPE` | Túl nagy vagy nem JSON törzs |
| 422 | `INVALID_INPUT` | Hibás mező; a `details.field` megnevezheti |
| 500 | `INTERNAL_ERROR` | Váratlan hiba; módosító kérésnél nem tudni, végbement-e a művelet. A `details.error_id` alapján kereshető a naplóban |
| 503 | `BUSY_TRY_AGAIN` | Zárolási ütközés, semmi nem változott; ismételhető |

Oldalaknál a 401 átirányítás a belépőoldalra, a `PASSWORD_CHANGE_REQUIRED` a jelszócseréhez (303), a többi hibaoldal.

## Oldalak

| Cím | Hozzáférés | Sablon |
|---|---|---|
| `GET /login`, `GET /m/login` | Nyilvános | `desktop/login`, `mobile/login` |
| `GET /password`, `GET /m/password` | Bejelentkezve, ideiglenes jelszóval is | `desktop/password`, `mobile/password` |
| `GET /`, `GET /m` | Bejelentkezve | `desktop/home`, `mobile/home` |
| `GET /users` | `user.manage` | `desktop/users` |
| `GET /users/{id}` | `user.manage` | `desktop/user` |

A `views/layout.php` a közös keret, a `views/error.php` a hibaoldal, a `views/menu.php` a menüpontok listája; a `permissions` bármelyik eleme elég a megjelenéshez, és a lista az útvonaléval egyezik. A `felület/oldal` sablonhoz a `public/assets/js/felület/oldal.js` modul töltődik be. A sablonok változói:

- belépés: `$returnTo` (ellenőrzött belső cím vagy `NULL`);
- jelszócsere: `$returnTo`, `$isTemporary`, `$currentUser`;
- kezdőlap: `$currentUser`; menüponthoz `$currentUser->actor->can(Permission::…)`;
- lista: `$list` (mint `GET /api/users`, ugyanazokkal a lekérdezési paraméterekkel) és `$filter` (`q`, `status`: a kért szűrő vagy `NULL`); adatlap: `$account` (mint `GET /api/users/{id}`); mindkettőnél `$options` (mint `GET /api/users/options`).

A `?notice=…` paramétert a felület teszi a címbe egy művelet utáni visszajelzéshez; a kiszolgáló nem használja, a szövegek a `js/core/message.js` fájlban vannak.

A `return` paraméter csak az alkalmazás létező, belépést igénylő oldala lehet, lekérdezési rész nélkül; bármi másnál a kezdőlap a cél.

## Statikus fájlok

A címet sablonban az `$asset('css/base.css')` adja; munkamenet egyikhez sem kell. A lenyomat a teljes `public/assets` mappa tartalmából készül, ezért bármely fájl változásakor minden cím új lesz. Build lépés nincs.

| Fájl | Cím | Kiadja |
|---|---|---|
| Stílus, kép | `/assets/css/base.css?v=<lenyomat>` | a webkiszolgáló |
| JavaScript-modul | `/index.php/assets/<lenyomat>/js/core/api.js` | a front controller, adatbázis nélkül |

A modulnál a lenyomat az útvonal része, így a relatív importok is ugyanabból a változatból töltődnek. A mostani lenyomatú válasz egy évig tárolható, a régi lenyomatú a friss tartalmat adja, tárolás nélkül. A webkiszolgálónak a `/index.php/…` címeket a front controllerhez kell továbbítania.

## Belépés és saját fiók

### `POST /api/login`

Hozzáférés: nyilvános, CSRF-tokennel.

```json
{"username": "anna", "password": "…", "surface": "desktop", "return_to": "/users"}
```

A `surface` értéke `desktop` vagy `mobile`, a használt belépőoldal szerint; ez adja a tétlenségi időt. A `return_to` elhagyható.

```json
{"data": {"user_id": 1, "redirect": "/users", "password_change_required": false, "csrf_token": "…"}}
```

A felület a `redirect` címre lép. Helyben kért jelszónál a `user_id` alapján ellenőrzi, hogy a lap felhasználója lépett-e be. Ideiglenes jelszónál ez a jelszócsere oldala, a kért céllal a `return` paraméterében.

| HTTP | Kód | Jelentés |
|---|---|---|
| 401 | `LOGIN_FAILED` | Hibás név vagy jelszó, inaktív fiók, lejárt ideiglenes jelszó; szándékosan nem különböztethető meg |
| 429 | `LOGIN_LOCKED` | Túl sok hibás próbálkozás; `details.retry_after_seconds` és `Retry-After` fejléc |

### `POST /api/logout`

Hozzáférés: bejelentkezve, ideiglenes jelszóval is. Törzs: `{}`. Válasz: `{"data": {"redirect": "/login"}}`, mobilon `/m/login`.

### `POST /api/password`

Hozzáférés: bejelentkezve, ideiglenes jelszóval is.

```json
{"current_password": "…", "new_password": "…", "return_to": "/users"}
```

Válasz: `{"data": {"redirect": "/users", "csrf_token": "…"}}`. Az aktuális eszköz bejelentkezve marad, a felhasználó többi munkamenete megszűnik.

| HTTP | Kód | Jelentés |
|---|---|---|
| 422 | `PASSWORD_NOT_ALLOWED` | Az új jelszó nem felel meg; az ok a `message` mezőben. Próbálkozásnak nem számít |
| 422 | `PASSWORD_INCORRECT` | Hibás jelenlegi jelszó; hibás próbálkozásnak számít |
| 429 | `LOGIN_LOCKED` | Mint a belépésnél; a munkamenet megmarad |

### `GET /api/session`

Hozzáférés: bejelentkezve. Az `X-Expected-User` itt elhagyható.

```json
{"data": {"user": {"id": 1, "username": "anna", "display_name": "Minta Anna"}, "surface": "desktop",
          "permissions": ["user.manage"], "csrf_token": "…"}}
```

A `permissions` csak a megjelenítéshez való; a jogot a kiszolgáló minden kérésnél ellenőrzi.

## Függő kérések

### `POST /api/requests/cancel`

Hozzáférés: bejelentkezve, külön jog nélkül; csak a saját kérés vonható vissza. Törzs: `{"request_id": "<uuid>"}`, a függő kérés azonosítója.

```json
{"data": {"recorded": false}}
```

- `false`: a művelet nem könyvelődött, és ezzel az azonosítóval már nem is fog: a késve megérkező eredeti kérés válasza 409 `REQUEST_ID_REUSED`. A mentett kérés törölhető, a művelet új azonosítóval elölről kezdhető.
- `true`: az eredeti művelet már rögzítve van, a visszavonás nem változtatott semmit. A mentett kérés törölhető, a friss adatokat be kell tölteni.

A még futó eredeti kérést megvárja, ezért a válasz akár 15 másodpercig is tarthat. Bármikor megismételhető azonos törzzsel; ha nem érkezik válasz, a mentett kérést meg kell tartani.

| HTTP | Kód | Jelentés |
|---|---|---|
| 409 | `REQUEST_ID_REUSED` | Az azonosítót más felhasználó kérése használta |
| 503 | `BUSY_TRY_AGAIN` | Az eredeti kérés még fut; a visszavonás nem történt meg, ismételhető |

## Felhasználók

Mindegyikhez `user.manage` kell. A felhasználó adatlapja (`user`):

```json
{"id": 7, "username": "bela", "display_name": "Minta Béla", "status": "ACTIVE", "roles": ["purchaser"],
 "temporary_password_expires_at": null, "locked_until": null, "last_login_at": "2026-12-27T08:15:00Z",
 "owner_ids": [3], "version": 2}
```

A `temporary_password_expires_at` csak ideiglenes jelszónál, a `locked_until` csak belépési zárolás alatt kitöltött.

| Végpont | Törzs | Válasz |
|---|---|---|
| `GET /api/users` | Lekérdezés: `status` (`ACTIVE`, `INACTIVE`), `q` (név részlete), `page` (1), `size` (50, legfeljebb 200) | `{"users": […], "page": 1, "size": 50, "total": 12}`; a sorokban nincs `owner_ids` és `version` |
| `GET /api/users/options` | – | `{"roles": [{"code", "name"}], "owners": [{"id", "code", "name", "status"}]}` az űrlaphoz |
| `GET /api/users/{id}` | – | adatlap |
| `POST /api/users` | `username`, `display_name`, `roles`, `owner_ids` | 201, kiadott jelszó |
| `PUT /api/users/{id}` | `version`, `display_name`, `roles`, `owner_ids`; mindig a teljes tartalom | adatlap |
| `POST /api/users/{id}/deactivate` | `version` | adatlap |
| `POST /api/users/{id}/reactivate` | `version` | adatlap |
| `POST /api/users/{id}/temporary-password` | `version` | kiadott jelszó |
| `POST /api/users/{id}/unlock` | `{}` | adatlap |

A kiadott jelszó válasza: `{"user": {…}, "temporary_password": "abcd-efgh-jkmn-pqrs", "expires_at": "…"}`. A jelszó csak ebben a válaszban szerepel; a felület ne tárolja, és az ablak bezárása után ne mutassa újra.

A `version` az adatlappal kapott érték; a módosítás válasza már az újat tartalmazza. A felhasználónév 3–64 karakter: ékezet nélküli betű, számjegy, pont, kötőjel, aláhúzás; kisbetűssé alakul, és később nem módosítható. A szerepkörök, a tulajdonosok és az állapot változása a felhasználót minden eszközén kilépteti; a megjelenített névé nem.

| HTTP | Kód | Jelentés |
|---|---|---|
| 404 | `USER_NOT_FOUND` | Nincs ilyen felhasználó |
| 409 | `CONCURRENT_CHANGE` | Közben más módosította; az adatlapot újra kell tölteni |
| 409 | `USERNAME_EXISTS` | Foglalt felhasználónév |
| 409 | `USER_STATUS_NOT_ALLOWED` | Már ebben az állapotban van, vagy inaktívnak kérnek jelszót |
| 409 | `OWN_ACCOUNT` | A saját fiókján ezt nem teheti meg: szerepkör, inaktiválás, ideiglenes jelszó, feloldás |
| 409 | `LAST_ADMIN` | Ő az utolsó aktív admin |
| 422 | `USER_ROLES_NOT_ALLOWED` | Nincs szerepkör, vagy a tulajdonosi felhasználó mással együtt szerepel |
| 422 | `USER_NEEDS_OWNER` | A tulajdonosi felhasználóhoz vagy a beszerzőhöz nincs tulajdonos |

## Átvétel

A `docs/spec-04-raktari-kepernyok.md` M1–M4 képernyőihez. Az átvételi zónába csak kollik kerülnek; a készlet a kolliból való betároláskor, közvetlenül a célhelyen jön létre. A kolli útja: `EXPECTED` → `ARRIVED` (lerakva a zónában, kipakolásra vár) → `DONE` (kipakolva).

A `GET /api/inbound/pending-items` kivételével mindegyikhez `receipt.confirm` kell, a kolli és a tétel felvételéhez helyette `inbound.authorize`; az olvasáshoz a készlet olvasásának joga is (`stock.view` vagy `stock.view_all`). Az idegen és a nem létező szállítmány, kolli és avizó válasza azonos: 404 `SHIPMENT_NOT_FOUND`, `PACKAGE_NOT_FOUND`, `NOTICE_NOT_FOUND`. A válaszok a munkamenet tulajdonosi szűrőjével készülnek; tételérték és pénznem egyikben sincs, `inbound.view_value` joggal sem.

### Oldalak

| Cím | Hozzáférés | Sablon | Változók a `$currentUser` mellett |
|---|---|---|---|
| `GET /m/receiving` | `receipt.confirm` | `mobile/receiving` | – |
| `GET /m/shipments/{id}` | `receipt.confirm` | `mobile/shipment` | `$shipmentId` |
| `GET /m/unpack` | `receipt.confirm` | `mobile/unpack` | – |
| `GET /m/packages/{id}` | `receipt.confirm` | `mobile/package` | `$packageId` |
| `GET /m/shipments/{id}/finish` | `receipt.confirm` | `mobile/finish` | `$shipmentId` |

Az oldal csak a keret, adatot nem tartalmaz; nem létező azonosítónál is megjelenik, a 404-et az adatkérés adja.

### Olvasás

| Végpont | Válasz (`data`) |
|---|---|
| `GET /api/shipments?status=ANNOUNCED,RECEIVING&q=…&page=1&size=50` | `{"shipments": […], "page", "size", "total"}` |
| `GET /api/shipments/{id}` | szállítmány a kollikkal |
| `GET /api/shipments/{id}/differences` | `{"missing_packages", "packages_not_done", "packages_without_stock", "lines", "unknown_goods"}` |
| `GET /api/packages?status=ARRIVED&number=…&page=1&size=50` | `{"packages": […], "page", "size", "total"}`, a kipakolásra váró kollik |
| `GET /api/packages/{id}` | kolli a cikkenként összesített mennyiségekkel |
| `GET /api/packages/{id}/item?code=…` | a beolvasott cikk a kollin, a célhelyével |
| `GET /api/packages/{id}/receipts` | `{"receipts": […]}` |
| `GET /api/inbound/pending-items?page=1&size=50` | `{"items": […], "page", "size", "total"}`, beérkezett, betárolásra váró áru |

A `status` vesszővel tagolt avizóállapotok listája (`ANNOUNCED`, `RECEIVING`, `DISCREPANCY`, `CLOSED`, `CANCELLED`), elhagyva mind; a szűrő a látható avizókra vonatkozik. A `q` a szállítmányazonosító vagy a rendszám részlete, a kis- és nagybetű nem számít. A folyamatban lévő (`RECEIVING`) szállítmány elöl áll, azon belül a legújabb.

```json
{"id": 5, "shipment_number": "SZ-1001", "source": "FILE", "carrier_name": "Minta Fuvar", "vehicle_plate": "ABC-123",
 "departed_on": "2026-12-27", "created_at": "2026-12-27T08:15:00Z",
 "notices": [{"id": 9, "owner_id": 3, "owner_code": "MINTA", "owner_name": "Minta Alkatrész Kft.",
              "status": "RECEIVING", "package_count": 12, "arrived_count": 3, "done_count": 1}]}
```

A `source` értéke `FILE` (kollilista) vagy `MANUAL` (kézi avizó); kézinél a `carrier_name`, a `vehicle_plate` és a `departed_on` `null`. Az `arrived_count` minden megérkezett kolli, a készek is; a `done_count` ebből a kész.

A szállítmány adatlapja ugyanez, és a `packages` lista:

```json
{"id": 21, "notice_id": 9, "owner_id": 3, "owner_name": "Minta Alkatrész Kft.", "package_number": "70001",
 "package_type": null, "origin": "ADVISED", "status": "ARRIVED", "zone": "R-01", "arrived_at": "2026-12-27T09:00:00Z", "done_at": null, "done_by": null,
 "line_count": 12, "received_line_count": 8, "has_receipts": true, "has_open_no_fit": false}
```

Az `origin` kollinál és cikknél is `ADVISED` (avizált) vagy `UNADVISED` (a jogosult vette fel; cikknél a várt mennyiség 0). A `status` értéke `EXPECTED`, `ARRIVED` vagy `DONE`. A `zone` az átvételi zóna vonalkódja; várt kollinál `null`, és `null` lehet a 2026-12-27-i átállás előtt átvett kollinál is. A `done_by` a készre jelentő neve. A `package_type` a kollilista szabad szövege, legfeljebb 64 karakter, vagy `null`.

A `has_receipts` igaz, ha a kolliból már tároltak be árut; akkor is, ha az átvétel javítása leltárra vár, pedig ilyenkor az átvett mennyiség nulla is lehet. A `has_open_no_fit` igaz, ha a kollihoz nyitott „nem fér el” jelzés vagy abból indult, nyitott áthelyezés tartozik.

| Művelet | Feltétele a kollin (az avizó mindig `RECEIVING`) |
|---|---|
| Átvétel visszavonása | `ARRIVED`, `has_receipts` és `has_open_no_fit` hamis |
| Kolli kész | `ARRIVED`, `has_open_no_fit` hamis |
| Kipakolás folytatása | `DONE` |

**A kipakolásra váró kollik** (`GET /api/packages`). A `status` kötelező, értéke csak `ARRIVED` lehet. Csak folyamatban lévő (`RECEIVING`) avizó kollija szerepel, a legrégebben átvett elöl. A `number` elhagyható; megadva pontos egyezésű kolliazonosító, így több találat azt jelenti, hogy a dolgozónak a szállítmány alapján kell választania. Az elemek a kolli fenti mezői, és `shipment_id`, `shipment_number`, `notice_status`.

**A kolli adatlapja** a fenti mezők mellett: `shipment_id`, `shipment_number`, `notice_status`, `invoice_number` (felvett kollinál `null` lehet) és `items`:

```json
{"item_id": 40, "item_number": "DEMO-100", "item_name": "Olajszűrő", "item_status": "ACTIVE", "origin": "ADVISED",
 "line_count": 2, "expected_quantity": 7, "received_quantity": 4, "damaged_quantity": 0, "on_hold_quantity": 0,
 "on_hold": false, "standard_location": "A-01-02",
 "no_fit_report": {"id": 7, "status": "RESOLVED", "transfer_id": 12, "transfer_status": "PENDING"},
 "obstacle": {"code": "ITEM_IN_TRANSFER", "message": "A cikk áthelyezése folyamatban van, …", "details": {"task_id": 12}}}
```

- `on_hold`: az áru visszatartandó (kivezetett cikk, vagy kifutó cikk nem avizált tételként); épként könyvelve is `ON_HOLD` állapottal, zárolt helyre kerül.
- `standard_location`: a cikk mostani standard helye vagy `null`.
- `obstacle`: a cikk ép darabjai szünetelnek (`ITEM_HAS_NO_FIT_REPORT` vagy `ITEM_IN_TRANSFER`), egyébként és visszatartandó árunál `null`. A sérült darab ilyenkor is betárolható. Az alakja a következő fejezet „Közös elemek” pontja szerinti.
- `no_fit_report`: a cikk legutóbbi jelzése ebből a kolliból, vagy `null`. A `transfer_id` és a `transfer_status` az abból indult áthelyezésé; `null`, ha nincs ilyen. Ha a jelzés `RESOLVED`, és az `obstacle` `null`, a maradék a `standard_location` helyre tárolható be.

**A beolvasott cikk** (`GET /api/packages/{id}/item`) az elem első tíz mezője (`item_id` … `on_hold_quantity`), és:

```json
{"on_hold": false, "can_report_no_fit": true,
 "targets": {
   "AVAILABLE": {"target_type": "STORAGE", "target": "A-01-02", "locations": [], "obstacle": null},
   "DAMAGED": {"target_type": "BLOCKED", "target": null, "locations": ["Z-01", "Z-02"], "obstacle": null}}}
```

- A `targets` kulcsa a könyveléskor küldendő `status`. A `target_type` a kiírandó teendő: `STORAGE` (a `target` a standard hely), `NEW_PART` (új cikk) vagy `BLOCKED` (sérült, illetve `on_hold` esetén az `AVAILABLE` ág is).
- A `locations` `NEW_PART` és `BLOCKED` típusnál a cikkhez most használható helyek, legfeljebb 10; elöl az, ahol a cikk már áll. Üres lista: most nincs ilyen hely. `STORAGE` típusnál mindig üres.
- Az `obstacle` az első akadály, amely miatt a könyvelés most elutasítaná az adott állapotú árut a jó célhelyen: a cikk mozgása szünetel, a standard hely nem használható, a kolli nincs átvéve (`PACKAGE_NOT_ARRIVED`) vagy már kész (`PACKAGE_DONE`), az avizó nem folyamatban lévő.
- `can_report_no_fit`: a „Nem fér el” jelzés most megadható. Lehet igaz akkor is, ha a standard hely állapota miatt a betárolás akadályozott.

A kódot a készletre vétellel azonos szabállyal oldja fel (cikkszám vagy vonalkód). Várt és kész kollinál is válaszol. Hibái (409): `ITEM_NOT_ON_NOTICE` (`details.known_item`; ismert cikknél itt `details.item_number` és `details.item_name` is, a készletre vételnél csak a `known_item`), `ITEM_AMBIGUOUS`.

**Beérkezett, betárolásra vár** (`GET /api/inbound/pending-items`). Hozzáférés: `stock.view` vagy `stock.view_all`, a saját látókörrel; `receipt.confirm` nem kell hozzá. A kipakolásra váró kollik hátralévő mennyisége tulajdonosonként és cikkenként, az okmány szerint: tételenként a várt és a betárolt különbsége, legalább nulla. Nem készlet, és nem foglalható. Elem:

```json
{"owner_id": 3, "owner_code": "MINTA", "owner_name": "Minta Alkatrész Kft.", "item_id": 40, "item_number": "DEMO-100",
 "item_name": "Olajszűrő", "item_status": "ACTIVE", "pending_quantity": 70, "package_count": 2}
```

A `receipts` eleme: `id`, `item_id`, `item_number`, `quantity`, `status`, `stock_status`, `location`, `received_by`, `received_at`, `corrected_at`, `correction_reason`, `reported_quantity`, `replacement_receipt_id`. A `location` a végleges hely, ahová az áru került. A `status` értéke `VALID`, `REVERSED` (javított) vagy `COUNT_REQUESTED` (a javítás leltárra vár), a `stock_status` értéke `AVAILABLE`, `DAMAGED` vagy `ON_HOLD`.

Az eltérések `missing_packages` (`EXPECTED`), `packages_not_done` (folyamatban lévő avizó `ARRIVED` kollija) és `packages_without_stock` (betárolt áru nélküli `DONE`) eleme kolli. Ha a `packages_not_done` nem üres, az átvétel nem fejezhető be. A `lines` a megérkezett kollik eltérő tételei; eleme: `id`, `notice_id`, `package_id`, `package_number`, `item_number`, `item_name`, `origin`, `expected_quantity`, `received_quantity`, `damaged_quantity`, `on_hold_quantity`; az `unknown_goods` eleme: `id`, `notice_id`, `package_id`, `description`, `quantity`, `reported_at`.

### Írás

Mindegyik törzsében `request_id` is van; a siker státusza 200. A `…_NOT_FOUND` kódok 404-et, a táblázat többi hibája 409-et ad.

| Végpont | Törzs | Főbb hibák |
|---|---|---|
| `POST /api/shipments/{id}/arrivals` | `package_number`, `zone` | `LOCATION_NOT_FOUND`, `LOCATION_WRONG_TYPE`, `LOCATION_STATUS_NOT_ALLOWED` (a zóna hibái), `PACKAGE_NOT_FOUND`, `PACKAGE_ALREADY_ARRIVED` (`details.package_id`; kész kollinál is), `NOTICE_STATUS_NOT_ALLOWED` |
| `POST /api/packages/{id}/undo-arrival` | – | `PACKAGE_HAS_RECEIPTS`, `PACKAGE_HAS_OPEN_NO_FIT`, `PACKAGE_NOT_ARRIVED`, `PACKAGE_DONE` |
| `POST /api/packages/{id}/receipts` | `item_code`, `location`, `quantity`, `status` (`AVAILABLE`, `DAMAGED`), `surplus_confirmed` (kötelező logikai) | `WRONG_LOCATION` (`details.expected_location`), `ITEM_HAS_NO_FIT_REPORT` (`details.report_id`), `ITEM_IN_TRANSFER` (`details.task_id`), `SURPLUS_NOT_CONFIRMED` (`details.expected`, `received`, `total`), `ITEM_NOT_ON_NOTICE`, `PACKAGE_NOT_ARRIVED`, `PACKAGE_DONE`, a hely hibái |
| `POST /api/packages/{id}/done` | – | `PACKAGE_HAS_OPEN_NO_FIT`, `PACKAGE_NOT_ARRIVED`, `PACKAGE_DONE`, `NOTICE_STATUS_NOT_ALLOWED` |
| `POST /api/packages/{id}/reopen` | – | `PACKAGE_NOT_DONE`, `NOTICE_STATUS_NOT_ALLOWED` |
| `POST /api/notices/{id}/unknown-goods` | `description` (legfeljebb 500 karakter), `quantity`, `package_id` (elhagyható) | `NOTICE_STATUS_NOT_ALLOWED` |
| `POST /api/shipments/{id}/finish` | – | `PACKAGES_NOT_DONE` (`details.packages`: `[{"id", "package_number"}]`), `NOTICE_STATUS_NOT_ALLOWED` |
| `POST /api/notices/{id}/packages` | `package_number`, `item_codes` (lista), `invoice_number` (elhagyható) | `PACKAGE_EXISTS`, `ITEM_NOT_FOUND` |
| `POST /api/packages/{id}/lines` | `item_code` | `ITEM_ON_PACKAGE`, `ITEM_NOT_FOUND`, `PACKAGE_DONE` |

A készletre vétel `location` mezője a végleges hely; a típusát a kiszolgáló dönti el: ép árunál a cikk standard helye, standard hely nélkül `NEW_PART`, sérült és visszatartandó árunál `BLOCKED`. Ha a cikknek van standard helye, az ép áru minden más helyére `WRONG_LOCATION` a válasz, egyébként a nem megfelelő típusra `LOCATION_WRONG_TYPE`; átvételi zónába semmi nem könyvelhető.

A `PACKAGE_HAS_OPEN_NO_FIT` részletei: `details.items`: `[{"item_number", "report_id", "transfer_id"}]`; a `transfer_id` `null`, ha a jelzés még rendezésre vár. A `done` előtt a felület írja ki az eltéréseket és kér megerősítést; a kiszolgáló ezt nem vizsgálja. Ha közben más könyvelt, a művelet utáni mennyiségeket a kolli adatlapja adja.

Nem avizált (`UNADVISED`) tételnél nincs `SURPLUS_NOT_CONFIRMED`: a felvétele már engedélyezés volt.

A hely hibái: `LOCATION_NOT_FOUND` (404); `LOCATION_WRONG_TYPE`, `LOCATION_STATUS_NOT_ALLOWED`, `LOCATION_NOT_USABLE` (más tulajdonosé, megnevezés nélkül) és `LOCATION_HAS_OTHER_ITEM` (409). Az utóbbi szerint a helyen ugyanannak a tulajdonosnak más cikke áll, vagy nyitott feladat miatt annak van fenntartva; a `details.location` a hely, a `details.item_number` a másik cikk. A sorrend: a kód feloldása (ismeretlen cikk, `ITEM_AMBIGUOUS`), a cikk szünetelése és a hely, a kolli állapota, végül a többlet. A többlet megerősítését tehát csak jó célhelynél kéri. A kolliban nem szereplő ismert cikknél a hely nem vizsgálható, ott a kolli állapota után `ITEM_NOT_ON_NOTICE` a hiba.

A készletre vétel válasza készletművelet: `owner_id`, `item_id`, `quantity`, `location_id`, `operation_id`, `stock_status`, `receipt_id` és a többi mező `null` értékkel. A `stock_status` a tényleges állapot: `ON_HOLD` esetén az áru visszatartott, akkor is, ha épként könyvelték.

A többi válasza: `{"shipment_id": 5, "notices": [{"id": 9, "status": "RECEIVING"}], "package_ids": [21], "line_id": null, "unknown_goods_id": null}`; a `notices` a művelet utáni állapot.

## Betárolás, új cikkek, áthelyezés

A `docs/spec-04-raktari-kepernyok.md` M5–M9 képernyőihez. A felsorolt jogok közül egy elég; az olvasáshoz a készlet olvasásának joga is kell (`stock.view` vagy `stock.view_all`). A válaszok a munkamenet tulajdonosi szűrőjével készülnek: az idegen és a nem létező rekord válasza azonos 404 (`ITEM_NOT_FOUND`, `REPORT_NOT_FOUND`, `TASK_NOT_FOUND`), idegen tulajdonos árujára semmi nem utal. Az olvasás nem zárol, ezért csak tájékoztat: a könyvelés mindent újra ellenőriz.

### Oldalak

| Cím | Hozzáférés | Sablon | Változók a `$currentUser` mellett |
|---|---|---|---|
| `GET /m/putaway` | `putaway.confirm` | `mobile/putaway` | – |
| `GET /m/no-fit` | `putaway.report`, `putaway.resolve` | `mobile/no-fit` | – |
| `GET /m/no-fit/{id}` | `putaway.report`, `putaway.resolve` | `mobile/no-fit-report` | `$reportId` |
| `GET /m/new-parts` | `assignment.create` | `mobile/new-parts` | – |
| `GET /m/new-parts/{id}` | `assignment.create` | `mobile/new-part` | `$itemId` |
| `GET /m/transfers` | `transfer.confirm`, `transfer.start`, `transfer.manage` | `mobile/transfers` | – |
| `GET /m/transfers/new` | `transfer.start` | `mobile/transfer-start` | – |
| `GET /m/transfers/{id}` | `transfer.confirm`, `transfer.start`, `transfer.manage` | `mobile/transfer` | `$taskId` |

Az oldal csak a keret; nem létező azonosítónál is megjelenik, a 404-et az adatkérés adja.

### Közös elemek

A `cikk`: `item_id`, `item_number`, `item_name`, `item_status`, `owner_id`, `owner_name`.

Az `obstacle` `null`, vagy az első akadály, amely miatt a könyvelés most elutasítaná a műveletet: `{"code", "message", "details"}`, ugyanazzal a kóddal, szöveggel és részletekkel, mint az írás hibája. A `details` itt mindig objektum, részletek nélkül üres. A vizsgálat egy darabra szól, ezért az `INSUFFICIENT_STOCK` szövegében a kért mennyiség 1.

### Olvasás

| Végpont | Hozzáférés | Válasz (`data`) |
|---|---|---|
| `GET /api/stock/location?barcode=…` | `putaway.confirm`, `putaway.resolve`, `transfer.start`, `stock.block` | a hely és a tartalma |
| `GET /api/putaway/target?source=…&code=…` | `putaway.confirm` | az új cikk helyen álló cikk betárolási célja |
| `GET /api/locations/free?q=…` | `assignment.create`, `putaway.resolve`, `transfer.start`, `transfer.manage` | `{"locations": ["A-01-03"], "total": 1}` |
| `GET /api/new-parts` | `assignment.create` | `{"items": […]}` |
| `GET /api/new-parts/{id}` | `assignment.create` | egy cikk; az `{id}` a cikk azonosítója |
| `GET /api/new-parts/{id}/item?source=…&code=…` | `assignment.create` | a beolvasott cikk ellenőrzése a hely kijelölése előtt |
| `GET /api/no-fit-reports` | `putaway.report`, `putaway.resolve` | `{"reports": […]}`, a nyitottak, a legrégebbi elöl |
| `GET /api/no-fit-reports/{id}` | `putaway.report`, `putaway.resolve` | egy jelzés, lezárt is |
| `GET /api/transfers` | `transfer.confirm`, `transfer.start`, `transfer.manage` | `{"transfers": […]}`, a nyitott teljes áthelyezések; a jelzésből indultak elöl, azon belül a legrégebbi |
| `GET /api/transfers/{id}` | mint fent | egy teljes áthelyezés, lezárt is; zárolási és feloldási feladatra 404 |
| `GET /api/transfers/{id}/item?code=…` | `transfer.confirm` | a beolvasott cikk ellenőrzése az igazolás előtt |

**A hely tartalma.** A nem létező hely 404 `LOCATION_NOT_FOUND`, a más tulajdonosé ugyanazt a választ adja, mint a könyvelés.

```json
{"barcode": "N-01", "type": "NEW_PART", "status": "ACTIVE",
 "assigned_item": null, "transfer_obstacle": null,
 "stock": [{"item_id": 40, "item_number": "DEMO-100", "item_name": "Olajszűrő", "item_status": "ACTIVE",
            "owner_id": 3, "owner_name": "Minta Alkatrész Kft.", "stock_status": "AVAILABLE",
            "quantity": 10, "reserved_quantity": 0, "free_quantity": 10}]}
```

Az `assigned_item` a standard helyhez rendelt `cikk`, nulla készletnél is. A `transfer_obstacle` ennek a cikknek az áthelyezését akadályozza, célhely nélkül vizsgálva (`ITEM_HAS_NO_FIT_REPORT`, `ITEM_IN_TRANSFER`, `LOCATION_STATUS_NOT_ALLOWED`, `PICK_IN_PROGRESS`, `OPEN_TASK_ON_LOCATION`, üres helynél `INSUFFICIENT_STOCK`); `null`, ha az áthelyezés indítható, vagy a helyhez nincs cikk rendelve. `RECEIVING` helynél a `stock` mindig üres. A `type` értéke lehet `RECEIVING`, `NEW_PART`, `STORAGE`, `PACKING`, `SHIPPING`, `BLOCKED`; a `stock_status` értéke `AVAILABLE`, `DAMAGED` vagy `ON_HOLD`.

**A betárolás célja.** A `source` csak `NEW_PART` hely lehet. A kódot a betárolással azonos szabállyal oldja fel; hibái is azok (`LOCATION_NOT_FOUND`, `LOCATION_WRONG_TYPE`, üres helynél `INSUFFICIENT_STOCK`, `ITEM_NOT_FOUND`, `ITEM_AMBIGUOUS`). Ha a cikk azonosítható, de most nem tárolható be, a válasz 200, kitöltött `obstacle` mezővel; standard hely nélkül `ITEM_HAS_NO_LOCATION`. A `cikk` mezői mellett:

```json
{"source": "N-02", "free_quantity": 5, "target": "A-01-01", "obstacle": null}
```

A `target` a cikk standard helye vagy `null`.

**Szabad helyek.** Aktív standard helyek összerendelés, készlet és rájuk mutató nyitott feladat nélkül, vonalkód szerint, legfeljebb 50; a `total` az összes találat. A `q` a vonalkód részlete, a kis- és nagybetű nem számít.

**Új cikk.** `NEW_PART` helyen szabad vagy foglalt készlettel álló, standard hely nélküli cikk:

```json
{"item_id": 41, "item_number": "DEMO-200", "item_name": "Első fékbetét készlet", "item_status": "ACTIVE", "owner_id": 3,
 "owner_name": "Minta Alkatrész Kft.",
 "dimensions": {"length_mm": 180, "width_mm": 120, "height_mm": 70, "weight_g": 1900},
 "locations": [{"barcode": "N-01", "quantity": 5}], "standard_location": null, "obstacle": null}
```

A `dimensions` `null`, ha nincs rögzítve. Az adatlap a kijelölés után is válaszol, amíg a cikk látható: ekkor a `standard_location` a helye, a `locations` a még `NEW_PART` helyen maradt áru. Az `obstacle` a hely kijelölésének akadálya a méretek hiánya és a már meglévő standard hely nélkül; azt a `dimensions` és a `standard_location` mutatja. Több helynél `null`, ha legalább az egyikről kijelölhető, különben az első hely akadálya; ha a cikkből egyik új cikk helyen sincs áru, `INSUFFICIENT_STOCK`.

**A beolvasott cikk ellenőrzése.** Mindkét végpont a könyveléssel azonosan oldja fel a kódot, és siker esetén az `item_id`, `item_number`, `item_name` mezőket adja; más cikknél 409 `WRONG_ITEM`. Áthelyezésnél az ismeretlen kód is `WRONG_ITEM`. Új cikknél a többi hiba a kijelölésé: `LOCATION_NOT_FOUND`, `LOCATION_WRONG_TYPE`, üres helynél `INSUFFICIENT_STOCK`, ismeretlen kódnál `ITEM_NOT_FOUND`, továbbá `ITEM_AMBIGUOUS`; `WRONG_ITEM` akkor is, ha a cikk nem ezen a helyen áll.

**Jelzés.** A `cikk` mezői mellett:

```json
{"id": 7, "status": "OPEN", "quantity": 40, "package_id": 21, "package_number": "70001", "standard_location": "A-01-02",
 "reported_by": "Raktári Dóra", "reported_at": "2026-12-27T09:00:00Z"}
```

A `quantity` a kolliban maradt darabszám, tájékoztatásul. A `standard_location` a cikk helye a jelzéskor. A `package_id` és a `package_number` a 2026-12-27-i átállás előtti, lezárt jelzésnél `null`.

Az adatlapon még: `dimensions` (mint fent), `standard_quantity`, `standard_reserved_quantity`, `total_quantity` (az új helyen várható összes darab: a standard hely készlete és a kolliban maradt; lezártnál `null`), `closed_by`, `closed_at` (nyitottnál `null`), `transfer_id` (a rendezéskor indult feladat, vagy `null`; a feladat lemondása után a jelzés újra nyitott, és ez is `null`) és `obstacle` (a rendezés akadálya; lezártnál `null`). A `status` értéke `OPEN`, `RESOLVED` vagy `CANCELLED`. Ha a `standard_quantity` nulla, a rendezés áthelyezési feladat nélkül, azonnal átírja a cikk helyét.

**Áthelyezés.** A `cikk` mezői mellett, a listában és az adatlapon is:

```json
{"id": 12, "status": "PENDING", "quantity": 60, "no_fit_report_id": 7, "package_id": 21, "package_number": "70001",
 "source": "A-01-02", "target": "B-02-01", "previous_target": null,
 "executor_id": null, "executor_name": null, "started_by": "Trouble Tímea", "created_at": "2026-12-27T09:10:00Z"}
```

A `status` értéke `PENDING`, `IN_PROGRESS`, `COMPLETED` vagy `CANCELLED`. A teljes mennyiség az egyetlen `source` helyről megy a `target` helyre. A `package_id` és a `package_number` csak jelzésből indult feladatnál kitöltött: a cikk maradéka ebben a kolliban vár, és az igazolás után a `target` helyre tárolható be. A `previous_target` a lecserélt, még nem ellenőrzött célhely: amíg ki van töltve, az áthelyezés nem igazolható.

### Írás

A méretek kivételével mindegyik törzsében `request_id` is van. A siker státusza 200, a válasz készletművelet, mint a készletre vételnél. A `…_NOT_FOUND` kódok 404-et, a többi 409-et ad. A hely hibái az átvételnél leírtak. Zárolási vagy feloldási feladat azonosítójára az áthelyezés írásai 409 `TASK_WRONG_TYPE` választ adnak.

| Végpont | Hozzáférés | Törzs | Főbb hibák |
|---|---|---|---|
| `POST /api/putaways` | `putaway.confirm` | `source` (csak `NEW_PART` hely), `item_code`, `quantity`, `target` | `WRONG_LOCATION` (`details.expected_location`), `INSUFFICIENT_STOCK` (`details.free`), `ITEM_HAS_NO_FIT_REPORT` (`details.report_id`), `ITEM_IN_TRANSFER` (`details.task_id`), `ITEM_HAS_NO_LOCATION`, `ITEM_STATUS_NOT_ALLOWED`, a hely hibái |
| `POST /api/no-fit-reports` | `putaway.report` | `package_id`, `item_code`, `quantity` | `PACKAGE_NOT_FOUND`, `ITEM_NOT_ON_NOTICE`, `ITEM_HAS_NO_LOCATION`, `ITEM_STATUS_NOT_ALLOWED` (visszatartandó áru), `ITEM_HAS_NO_FIT_REPORT`, `ITEM_IN_TRANSFER`, `PACKAGE_NOT_ARRIVED`, `PACKAGE_DONE`, `NOTICE_STATUS_NOT_ALLOWED` |
| `POST /api/no-fit-reports/{id}/cancel` | `putaway.report`, `putaway.resolve` | – | `REPORT_CLOSED` |
| `POST /api/no-fit-reports/{id}/resolve` | `putaway.resolve` és `transfer.start` együtt | `target` | `REPORT_CLOSED`, `OPEN_TASK_ON_LOCATION`, `PICK_IN_PROGRESS`, `LOCATION_NOT_FREE`, a hely hibái |
| `PUT /api/items/{id}/dimensions` | `assignment.create` | `length_mm`, `width_mm`, `height_mm`, `weight_g`, `previous` | `CONCURRENT_CHANGE` (`details.dimensions`: a mostani értékek vagy `null`) |
| `POST /api/assignments` | `assignment.create` | `source`, `item_code`, `target` | `ITEM_HAS_LOCATION` (`details.expected_location`), `WRONG_ITEM` (a cikk nem ezen a helyen áll), `ITEM_HAS_NO_DIMENSIONS`, `LOCATION_NOT_FREE`, `INSUFFICIENT_STOCK`, `OPEN_TASK_ON_LOCATION`, a hely hibái |
| `POST /api/transfers` | `transfer.start` | `item_id`, `target` | `ITEM_HAS_NO_LOCATION`, `ITEM_IN_TRANSFER`, `ITEM_HAS_NO_FIT_REPORT`, `OPEN_TASK_ON_LOCATION`, `PICK_IN_PROGRESS`, `LOCATION_NOT_FREE`, `INSUFFICIENT_STOCK`, a hely hibái |
| `POST /api/transfers/{id}/pick-up` | `transfer.confirm` | `source` | `WRONG_LOCATION`, `TASK_CLOSED`, `TASK_TAKEN` (`details.executor_name`) |
| `POST /api/transfers/{id}/confirm` | `transfer.confirm` | `source`, `item_code`, `target`, `source_empty` (kötelező logikai), `found_quantity` (elhagyható) | `TASK_NOT_PICKED_UP`, `TASK_TAKEN` (`details.executor_name`), `WRONG_LOCATION`, `WRONG_ITEM`, `SOURCE_NOT_EMPTY`, `TASK_CLOSED`, `PREVIOUS_TARGET_NOT_CONFIRMED` |
| `POST /api/transfers/{id}/change-target` | `transfer.manage` | `target` | `LOCATION_NOT_FREE`, `TASK_CLOSED`, `PREVIOUS_TARGET_NOT_CONFIRMED` |
| `POST /api/transfers/{id}/previous-target-empty` | `transfer.confirm` | `location` | `WRONG_LOCATION`, `NO_PREVIOUS_TARGET`, `TASK_CLOSED` |
| `POST /api/transfers/{id}/cancel` | `transfer.manage` | `source` (megkezdett feladatnál kötelező, egyébként elhagyható) | `WRONG_LOCATION`, `TASK_CLOSED`, `PREVIOUS_TARGET_NOT_CONFIRMED` |

- **Rendezés:** készletmozgás nem készül. Ha a standard helyen van készlet, a válasz `task_id` mezője az elindított áthelyezés, a `quantity` az átviendő mennyiség. Üres standard helynél a `task_id` `null`, a `quantity` 0, és a cikk standard helye azonnal a `target`.
- **Lemondás:** készlethatása nincs. Jelzésből indult feladatnál a jelzés újra nyitott, a válasz `report_id` mezője nevezi meg.
- **Felvétel átvétele:** a `pick-up` elhagyható `take_over` (logikai) mezője nélkül más megkezdett feladata 409 `TASK_TAKEN`. A felület ekkor megnevezi a végrehajtót, és megerősítés után új `request_id`-val, `take_over: true` értékkel küldi újra. A `confirm` ugyanígy `TASK_TAKEN` hibát ad, ha a feladatot közben más vette át: igazolni csak a mostani végrehajtó tud, a korábbinak előbb újra fel kell vennie.
- **Talált darabszám:** a `found_quantity` nulla vagy pozitív egész; a 0 azt jelenti, hogy a forráshelyen semmi nem volt. Az eltérés a könyvelést nem módosítja: a teljes mennyiség átkerül, és leltárkérés készül.
- **Méretek:** a négy érték 1 és 999 999 közötti egész, együtt kötelező; ezen kívül 422. A `previous` kötelező mező: az űrlap betöltésekor látott négy érték objektuma, vagy `null`, ha nem volt. Eltérésnél semmi nem változik. Hiányzó mezőnél 422, a `details.field` például `previous.width_mm`. Nincs `request_id`; ha a mostani értékek már a kértek, a válasz siker, ezért a kérés megismételhető. A válasz: `{"dimensions": {…}}`.

## Zárolás és feloldás

A `docs/spec-04-raktari-kepernyok.md` M10 képernyőjéhez. A „Betárolás, új cikkek, áthelyezés” fejezet közös szabályai (jogok, 404, `cikk`, `obstacle`, `request_id`, a hely hibái) itt is érvényesek.

| Oldal | Hozzáférés | Sablon | Változók a `$currentUser` mellett |
|---|---|---|---|
| `GET /m/blocks` | `transfer.confirm`, `stock.block` | `mobile/blocks` | – |
| `GET /m/blocks/new` | `stock.block` | `mobile/block-start` | – |
| `GET /m/blocks/{id}` | `transfer.confirm`, `stock.block` | `mobile/block` | `$taskId` |

### Olvasás

| Végpont | Hozzáférés | Válasz (`data`) |
|---|---|---|
| `GET /api/blocks` | `transfer.confirm`, `stock.block` | `{"tasks": […]}`, a nyitott zárolások és feloldások, a legrégebbi elöl |
| `GET /api/blocks/{id}` | mint fent | egy feladat, lezárt is; áthelyezési vagy más feladatra 404 `TASK_NOT_FOUND` |
| `GET /api/blocks/target?source=…&code=…` | `stock.block` | az indítás adatai a beolvasott hely és cikk alapján |

**Feladat.** A `cikk` mezői mellett, a listában és az adatlapon is:

```json
{"id": 15, "type": "BLOCK", "status": "PENDING", "quantity": 5, "source": "A-01-01", "target": "Z-01",
 "source_status": "AVAILABLE", "target_status": "DAMAGED",
 "started_by": "Trouble Tímea", "created_at": "2026-12-28T09:10:00Z"}
```

A `type` értéke `BLOCK` vagy `UNBLOCK`; a `status` értéke `PENDING`, `COMPLETED` vagy `CANCELLED`. Az adatlapon még `obstacle`: az igazolás akadálya, a célhelyet helyesnek véve; lezárt feladatnál `null`.

**Az indítás adatai.** A kódot az indítással azonos szabállyal oldja fel, hibái is azok (`LOCATION_NOT_FOUND`, `LOCATION_WRONG_TYPE`, üres helynél `INSUFFICIENT_STOCK`, `ITEM_NOT_FOUND`, `ITEM_AMBIGUOUS`). Azonosított cikknél a válasz 200. A `cikk` mezői mellett:

```json
{"type": "UNBLOCK", "source": "Z-01",
 "stock": [{"stock_status": "DAMAGED", "quantity": 5, "reserved_quantity": 0, "free_quantity": 5}],
 "target": "A-01-01", "locations": [], "obstacle": null}
```

- A `type` a `source` típusából adódik: `STORAGE` és `NEW_PART` helynél `BLOCK`, `BLOCKED` helynél `UNBLOCK`.
- A `stock` a cikk készletsorai a helyen, állapotonként; üres, ha a cikk nem itt áll (ekkor az `obstacle` `INSUFFICIENT_STOCK`).
- A `target` feloldásnál a cikk standard helye, egyébként `null`. A `locations` a választható helyek vonalkódja: zárolásnál a `BLOCKED`, standard hely nélküli cikk feloldásánál a `NEW_PART` helyek, a kolli kipakolásánál használt szabállyal; egyébként üres.
- Az `obstacle` az indítás akadálya, a `locations` helyei nélkül vizsgálva; feloldásnál a cikk standard helyének akadálya is, mert az a cél. `INSUFFICIENT_STOCK` csak akkor, ha egyik állapotban sincs szabad darab.

### Írás

| Végpont | Hozzáférés | Törzs a `request_id` mellett | Főbb hibák |
|---|---|---|---|
| `POST /api/blocks` | `stock.block` | `source`, `item_code`, `source_status`, `quantity`, `target`, `target_status` (`DAMAGED` vagy `ON_HOLD`) | `INSUFFICIENT_STOCK` (`details.free`), `ITEM_HAS_NO_FIT_REPORT`, `ITEM_IN_TRANSFER`, `LOCATION_HAS_OTHER_ITEM`, a hely hibái |
| `POST /api/unblocks` | `stock.block` | `source`, `item_code`, `source_status`, `quantity`, `target` (csak standard hely nélküli cikknél, egyébként elhagyandó) | mint fent, továbbá `ITEM_HAS_NO_LOCATION`, `ITEM_STATUS_NOT_ALLOWED` |
| `POST /api/blocks/{id}/confirm` | `transfer.confirm`, `stock.block` | `target` | `WRONG_LOCATION` (`details.expected_location`), `TASK_CLOSED`, `TASK_WRONG_TYPE`, `ITEM_HAS_NO_FIT_REPORT`, `ITEM_IN_TRANSFER`, a hely hibái |
| `POST /api/unblocks/{id}/confirm` | `transfer.confirm`, `stock.block` | `target` | mint fent, továbbá `ITEM_STATUS_NOT_ALLOWED`; `WRONG_LOCATION` akkor is, ha a cikk közben standard helyet kapott |
| `POST /api/blocks/{id}/cancel` | `stock.block` | – (mindkét feladatfajtához) | `TASK_CLOSED`, `TASK_WRONG_TYPE` |

Az indítás válaszának `task_id` mezője az új feladat; készletmozgás csak az igazoláskor készül. Ismeretlen `source_status` vagy `target_status` érték 422 `INVALID_INPUT`.

## Irodai beérkeztetés

A `docs/spec-04-raktari-kepernyok.md` I1, I2, I4 és I6 képernyőihez. Az oldalak a kiszolgálón, adattal együtt készülnek, mint a felhasználók listája; olvasó JSON-végpont nem tartozik hozzájuk. Az idegen és a nem létező rekord oldala azonos 404. Minden adat a munkamenet tulajdonosi szűrőjével készül. A kolli és a tétel felvételét az „Átvétel” fejezet végpontjai végzik.

### Oldalak

Az olvasás joga `stock.view` vagy `stock.view_all`; lent: „olvasás”.

| Cím | Hozzáférés | Sablon | Változók a `$currentUser` mellett |
|---|---|---|---|
| `GET /inbound` | olvasás | `desktop/inbound` | `$list`, `$filter` |
| `GET /inbound/pending` | olvasás | `desktop/inbound-pending` | `$list` |
| `GET /inbound/shipments/{id}` | olvasás | `desktop/inbound-shipment` | `$shipment`, `$differences` |
| `GET /inbound/packages/{id}` | olvasás | `desktop/inbound-package` | `$package`, `$receipts` |
| `GET /inbound/files` | olvasás | `desktop/inbound-files` | `$list`, `$filter` |
| `GET /inbound/files/{id}` | olvasás | `desktop/inbound-file` | `$file` |
| `GET /items/new` | `item.manage`, `item.manage_all` | `desktop/item-new` | `$owners`, `$prefill` |

- **`/inbound`:** paraméterei a `GET /api/shipments` paraméterei (`status`, `q`, `page`, `size`), a `$list` a válasza. A `$filter`: `status` (a kért állapotok listája, üresen mind) és `q`. Az eltérésre várók szűrője: `status=DISCREPANCY`.
- **`/inbound/pending`:** a `$list` a `GET /api/inbound/pending-items` válasza, `page` és `size` paraméterrel.
- **Szállítmány:** a `$shipment` a `GET /api/shipments/{id}` válasza; az avizók mezői mellett `original_notice_id`, `closed_at` és `closing_note`. A `closing_note` `null` annak, aki nem lát minden tulajdonost, akkor is, ha van megjegyzés: a lap ilyenkor ne állítsa, hogy nincs. A `$differences` a `GET /api/shipments/{id}/differences` válasza; az `unknown_goods` a lezártakat is tartalmazza, `status` (`OPEN`, `RESOLVED`) és `resolution_note` mezővel, ez utóbbi a `closing_note` szabályával.
- **Kolli:** a `$package` a `GET /api/packages/{id}` válasza, `source` (a szállítmányé) és `lines` mezővel. A tétel mezői az eltérések `lines` mezői, és `purchase_order_number`, `purchase_order_line`. `inbound.view_value` joggal `value_amount` (tizedes szöveg vagy `null`) és `value_currency` is; jog nélkül a két kulcs hiányzik. A `$receipts` a `GET /api/packages/{id}/receipts` listája.
- **`/inbound/files`:** `status` (`RECEIVED`, `PROCESSING`, `PROCESSED`, `FAILED`, `REJECTED`; elhagyva mind), `page`, `size`. A `$list`: `{"files": […], "page", "size", "total"}`, a fájl mezői: `id`, `channel_code`, `original_name`, `status`, `attempt_count`, `received_at`, `finished_at`, `rejection_reason` (a `closing_note` szabályával), `owners` (`id`, `code`, `name`).
- **Fájl:** a `$file` a fenti mezők, és `errors`: `{"rows": […], "page", "size", "total"}`, a legutóbbi próbálkozás elöl. Egy hiba: `id`, `attempt`, `owner_id`, `line_number`, `field`, `received_value`, `code`, `message`, `created_at` és `new_item`. A `new_item` `{"owner_id", "item_number"}` az `ITEM_UNKNOWN` sornál, ha a néző a tulajdonos cikkeit kezelheti, a tulajdonos aktív, és a kapott érték cikkszámként használható; egyébként `null`.
- **`/items/new`:** az `$owners` a kezelhető, aktív tulajdonosok (`id`, `code`, `name`). A `$prefill` az elhagyható `owner_id`, `item_number` és `file_id` paraméterből: `{"owner_id", "item_number", "file_id"}`; ami hibás vagy nem látható, `null`, külön üzenet nélkül.

### Írás

Az avizó, szállítmány, jelzés és átvétel műveleteinek törzsében `request_id` is van, ezeket a `submitOnce()` küldi; a siker státusza 200, a válasz mint az átvétel írásainál. A `…_NOT_FOUND` kód 404, a többi 409, a hibás bevitel 422 `INVALID_INPUT`.

| Végpont | Hozzáférés | Törzs | Feltétel; főbb hibák |
|---|---|---|---|
| `POST /api/notices/{id}/close` | `inbound.resolve` | `note` | `DISCREPANCY` állapot, nincs nyitott jelzés; `NOTICE_STATUS_NOT_ALLOWED`, `UNKNOWN_GOODS_OPEN` |
| `POST /api/notices/{id}/reopen` | `inbound.resolve` | – | `DISCREPANCY` állapot; `NOTICE_STATUS_NOT_ALLOWED` |
| `POST /api/notices/{id}/cancel` | `inbound.resolve` | `reason` | `RECEIVING` állapotú, kézi avizó, készletre vett darab, nyitott jelzés és „nem fér el” jelzés nélkül; `NOTICE_STATUS_NOT_ALLOWED`, `NOTICE_NOT_MANUAL`, `NOTICE_HAS_RECEIPTS`, `UNKNOWN_GOODS_OPEN`, `PACKAGE_HAS_OPEN_NO_FIT` |
| `POST /api/shipments/{id}/close-not-arrived` | `inbound.resolve` | `note` | minden avizó `ANNOUNCED`; `NOTICE_STATUS_NOT_ALLOWED` |
| `POST /api/shipments/{id}/cancel` | `inbound.resolve` | `reason` | mint fent |
| `POST /api/unknown-goods/{id}/resolve` | `inbound.authorize` | `note` | nyitott jelzés; `UNKNOWN_GOODS_CLOSED` |
| `POST /api/receipts/{id}/correct` | `inbound.resolve` | `quantity` (0 vagy több, a könyveltnél kisebb), `reason`, `count_location` (elhagyható) | `VALID` állapotú átvétel, folyamatban lévő vagy eltérésre váró avizón; `NOTICE_STATUS_NOT_ALLOWED`, `COUNT_LOCATION_REQUIRED`, `RECEIPT_NOT_FOUND`, `RECEIPT_NOT_VALID`, `OWNER_INACTIVE`, a cikk szünetelése, a hely hibái |
| `POST /api/inbound-files/{id}/restart` | `interface.manage` | – (nincs `request_id`) | `FAILED` állapot; `FILE_STATUS_NOT_ALLOWED` (`details.status`) |
| `POST /api/inbound-files/{id}/reject` | `interface.manage` | `reason` (nincs `request_id`) | mint fent |
| `POST /api/items` | `item.manage`, `item.manage_all` | `owner_id`, `item_number`, `name`, `barcode` (elhagyható; nincs `request_id`) | `OWNER_NOT_FOUND`, `OWNER_INACTIVE`, `ITEM_NUMBER_EXISTS`, `ITEM_BARCODE_EXISTS` |

- A szöveges mezők (`note`, `reason`) kötelezők, legfeljebb 500 karakteresek. Sortörést a kiszolgáló nem fogad (422 `INVALID_INPUT`); a felület küldés előtt szóközre cseréli.
- **Átvétel javítása:** a válasz készletművelet. Ha a `count_request_id` ki van töltve, készletmozgás nem készült, hanem leltárkérés. `COUNT_LOCATION_REQUIRED` hibánál a felület elkéri a leltározandó helyet, és új `request_id`-val küldi újra.
- **Fájl:** a válasz `{"id": 7, "status": "RECEIVED"}`, elvetésnél `REJECTED`. Bizonytalan kimenetelnél az adatlap újratöltése mutatja az állapotot.
- **Cikk:** a válasz 201: `{"item_id", "owner_id", "item_number", "item_name"}`, a cikkszám már nagybetűs. Bizonytalan kimenetelnél az ismétlés `ITEM_NUMBER_EXISTS` hibája jelzi, hogy a cikk létrejött.
