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

**Ismétlés.** A készletmozgások és a beérkeztetés későbbi végpontjai `request_id` (UUID) mezőt kapnak. Ezt a felület a művelet indításakor egyszer állítja elő, és hálózati hiba, 401, 500 vagy 503 után változatlan tartalommal, ugyanazzal az azonosítóval küldi újra; így nem könyvelődik kétszer. A képernyők ezeket a végpontokat csak a `submitOnce()` függvénnyel (`js/core/pending.js`) hívják, nem közvetlenül a `request()`-tel: az állítja elő az azonosítót, menti a függő kérést, és kezeli az ismétlést. A függő kérés a `POST /api/requests/cancel` végponttal vonható vissza. Hiányzó vagy hibás alakú azonosító: 422 `INVALID_INPUT`, `details.field`: `request_id`. A lenti végpontoknak nincs `request_id`-ja, helyette:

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
