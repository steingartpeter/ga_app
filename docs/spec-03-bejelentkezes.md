# Specifikáció 03 – Bejelentkezés és felhasználókezelés

Jelölések a `spec-01` szerint: **[K]** a megrendelő döntése vagy a `CLAUDE.md` előírása, **[F]** feltételezés, **[J]** javaslat. A szakasz vagy táblázat elején álló jelölés az eltérően nem jelölt részekre is érvényes.

## 1. Cél és hatókör

**Cél:** minden kérés mögött azonosított, aktív felhasználó álljon, pontosan a saját jogaival és tulajdonosaival. A domain réteg `Actor` objektuma kizárólag innen jöhet.

**Hatókörben:** belépés, kilépés, munkamenet, jelszócsere, felhasználók kezelése, a webes alapréteg (útválasztás, CSRF, hibaválaszok), valamint az első képernyők.

**Hatókörön kívül:** kártyás vagy PIN-es belépés, e-mail-küldés, kétlépcsős azonosítás, szerepkörök szerkesztése a felületen (a szerepkörök jogai csak migrációval változnak), a készlet- és beérkeztetési képernyők.

## 2. Jogosultságok

| Művelet | Jogosultság | Szerepkör | Forrás |
|---|---|---|---|
| Belépés, kilépés, saját jelszó cseréje | Aktív fiók | Mind | K |
| Felhasználó felvétele, módosítása, inaktiválása, ideiglenes jelszó, zárolás feloldása | `user.manage` (új) | `admin` | K; a név J |

- Egy felhasználónak több szerepköre lehet, a jogai összeadódnak **[J]**.
- Az `owner_user` más szerepkörrel nem vonható össze **[J]**. A megbízó embere így tévedésből sem láthatja más tulajdonos készletét.
- `owner_user` és `purchaser` szerepkörhöz legalább egy tulajdonost hozzá kell rendelni **[J]**, különben a felhasználó semmit nem látna.

## 3. Folyamat

### 3.1 Belépés

1. A felhasználó megadja a nevét és a jelszavát, a mobil eszközön is **[K]**. A névnél a kis- és nagybetű nem számít.
2. Sikeres belépéskor új munkamenet-azonosító készül **[K]**, és a belépés naplóba kerül.
3. Ideiglenes jelszónál a jelszócsere következik (3.4), egyébként a kezdőlap vagy az eredetileg kért oldal. Átirányítani csak az alkalmazáson belüli címre szabad.

Hibás név, hibás jelszó és inaktív fiók esetén a válasz azonos: „Hibás felhasználónév vagy jelszó.” A válaszidő sem árulhatja el, létezik-e a fiók, ezért ismeretlen névnél is lefut egy jelszóellenőrzés **[J]**.

### 3.2 Hibás próbálkozások

| Szabály | Forrás |
|---|---|
| 5 egymást követő hibás próbálkozás után a fiók 15 percre zárolódik | K |
| Az admin a zárolást korábban feloldhatja | K |
| Sikeres belépés vagy 15 hibamentes perc nullázza a számlálót | J |
| Zárolás alatt a helyes jelszó is elutasított; az ekkori próbálkozás nem hosszabbítja meg a zárolást | J |
| Nem létező névre ugyanez a szabály és üzenet vonatkozik, így a zárolás sem árulja el, létezik-e a fiók | J |
| Egy hálózati címről 15 perc alatt legfeljebb 30 hibás próbálkozás engedett, a nevektől függetlenül | J |
| A már belépett felhasználó munkamenetét a zárolás nem szakítja meg | J |

- Az 5. hibás próbálkozás válasza még a hibás jelszóé, a zárolás a következőtől látszik. A sikeres belépés a hálózati cím számlálójából csak a saját próbálkozását veszi vissza.
- A korlát elérése egyszer kerül naplóba, a miatta elutasított további kérések nem.
- IPv6-címnél az első 64 bit számít egy címnek, különben egy gép tetszőleges számú címről próbálkozhatna.
- A próbálkozást a rendszer a jelszó ellenőrzése **előtt** számolja el, a siker nullázza. Így sok egyszerre küldött kérés sem kerülheti meg a korlátot **[J]**.
- Ismeretlen névnél a beírt szöveg nem kerül naplóba, mert tévedésből a jelszó is odakerülhet **[J]**.
- A hálózati cím a közvetlen kapcsolaté. Továbbított fejlécet a rendszer csak a beállításban felsorolt proxytól fogad el **[J]**.

### 3.3 Munkamenet

| Szabály | Iroda | Mobil | Forrás |
|---|---|---|---|
| Kiléptetés tétlenség után | 30 perc | 60 perc | K |
| Újbóli belépés a belépéstől számítva | 12 óra | 12 óra | K |

- A felület típusa belépéskor rögzül, attól függően, melyik belépőoldalt használták **[J]**.
- A háttérben futó automatikus frissítés nem számít tevékenységnek **[J]**.
- A felhasználó állapotát, jogait és tulajdonosait a rendszer minden kérésnél az adatbázisból olvassa **[J]**. A munkamenet csak a felhasználó azonosítóját és a biztonsági változatszámát tárolja.
- Jelszó, szerepkör, tulajdonos vagy állapot változásakor a változatszám nő, és a felhasználó minden munkamenete érvénytelen lesz **[J]**. Saját jelszócserénél az aktuális munkamenet új azonosítóval megmarad.
- Egy felhasználó egyszerre több eszközön is dolgozhat **[J]**.
- Ha a munkamenet munka közben jár le, a mobil felület belépés után ugyanoda tér vissza. A függőben lévő kérés az eredeti `request_id`-val ismételhető, ezért kétszer nem könyvelődik **[J]**.
- A süti `HttpOnly`, `Secure` és `SameSite=Lax` **[K]**.
- Kilépni csak POST kéréssel lehet, a munkamenet a kiszolgálón is törlődik.

### 3.4 Jelszó

| Szabály | Forrás |
|---|---|
| Legalább 12 karakter; nincs kötelező speciális karakter és rendszeres csere | K |
| Legfeljebb 72 bájt, mert a `password_hash` alapértelmezett eljárása a többit figyelmen kívül hagyná. Hosszabb jelszó elutasítva, nem levágva | J |
| Nem tartalmazhatja a felhasználónevet, és nem szerepelhet a helyben tárolt, gyakori jelszavakat tartalmazó listán | J |
| Az új jelszó nem egyezhet a jelenlegivel | J |
| Saját csere a jelenlegi jelszó megadásával; a hibás jelenlegi jelszó a 3.2 szerint hibás próbálkozásnak számít | J |

**Elfelejtett jelszó [K]:** az admin ideiglenes jelszót ad, amelyet az első belépéskor le kell cserélni.

- Az ideiglenes jelszót a rendszer generálja, és egyszer mutatja meg az adminnak **[J]**. Nem naplózza, és később nem olvasható vissza.
- 72 óráig érvényes **[J]**. A lejárat a már belépett, de jelszót még nem cserélt felhasználót is kilépteti. Kiadása megszünteti a fiók zárolását és minden korábbi munkamenetét.
- Lecseréléséig csak a jelszócsere és a kilépés érhető el, közvetlen kéréssel is.

### 3.5 Felhasználók kezelése

- Az admin megadja a felhasználónevet, a megjelenített nevet, a szerepköröket és a tulajdonosokat; a rendszer ideiglenes jelszót ad.
- A felhasználónév 3–64 karakter: ékezet nélküli betű, számjegy, pont, kötőjel, aláhúzás **[J]**. Legalább egy szerepkör kötelező.
- A felhasználónév később nem módosítható, és felhasználó nem törölhető, mert a napló hivatkozik rá **[J]**. A távozó munkatárs `INACTIVE` lesz, és később visszaállítható.
- Az admin a saját szerepköreit nem módosíthatja, magát nem inaktiválhatja, a saját zárolását nem oldhatja fel, és magának nem adhat ideiglenes jelszót. Inaktív felhasználónak nem adható jelszó. Az utolsó aktív admin sem inaktiválható, és a szerepköre sem vehető el **[J]**. Két admin egyidejű műveleténél is marad aktív admin.
- Két admin egyidejű módosításánál a második figyelmeztetést kap, és nem írja felül az elsőt **[J]**.
- **Az első admint** parancssori eszköz hozza létre a kiszolgálón: `bin/create-admin.php` **[J]**. Ugyanez ad új ideiglenes jelszót, ha egyetlen admin sem tud belépni. Alapértelmezett jelszó nincs.

### 3.6 Webes alapréteg

- Az egyetlen webről elérhető mappa a `public/` **[K]**. Bejelentkezés nélkül csak a belépőoldalak és a statikus fájlok érhetők el; új végpont alapértelmezésben védett **[K]**.
- Minden állapotváltoztató kéréshez CSRF-token kell, a belépéshez is **[K]**. GET nem módosít adatot **[K]**.
- Minden válasz fejlécei: CSP `default-src 'self'` **[K]**, valamint beágyazás és típuskitalálás tiltása **[J]**. Bejelentkezést igénylő válasz nem gyorsítótárazható **[J]**.

| Helyzet | JSON válasz | Oldal |
|---|---|---|
| Nincs vagy lejárt a munkamenet | 401 `UNAUTHENTICATED` | Átirányítás a belépéshez |
| Ideiglenes jelszó cseréje szükséges | 403 `PASSWORD_CHANGE_REQUIRED` | Átirányítás a jelszócseréhez |
| Hiányzó vagy hibás CSRF-token | 403 `CSRF_INVALID` | Hibaoldal |
| Nincs jogosultság | 403 `FORBIDDEN` | Hibaoldal |
| Nem létező rekord vagy más tulajdonosé | 404 | Hibaoldal |
| Túl sok próbálkozás | 429 `LOGIN_LOCKED` | Üzenet a belépőoldalon |
| Váratlan hiba | 500, általános üzenettel és hibaazonosítóval; a részlet a naplóban | Hibaoldal |

### 3.7 Képernyők

| Képernyő | Iroda | Mobil |
|---|---|---|
| Belépés | igen | igen, nagy beviteli mezőkkel |
| Jelszócsere | igen | igen |
| Kezdőlap: csak a felhasználó jogaihoz tartozó menüpontok | igen | igen |
| Felhasználók listája és adatlapja | igen | nem |

A menüpont elrejtése kényelmi szolgáltatás; a jogot a kiszolgáló minden kérésnél ellenőrzi **[K]**. Belépés után a kezdőfelület a belépőoldal szerinti **[J]**.

## 4. Állapotok

| Entitás | Átmenetek |
|---|---|
| Felhasználó | `ACTIVE` ↔ `INACTIVE`, `user.manage` joggal |
| Jelszó | ideiglenes → saját, a felhasználó cseréjével; bármely → ideiglenes, az admin műveletével |
| Belépési zárolás | nyitott → zárolt az 5. hibánál; zárolt → nyitott 15 perc után vagy feloldással |

A zárolás külön dolog az inaktiválástól: magától megszűnik, és nem érinti a fiók állapotát.

## 5. Adatigény

| Adat | Tartalom | Megkötés |
|---|---|---|
| `users` bővítése | ideiglenes-e a jelszó, az ideiglenes jelszó lejárata, biztonsági változatszám, az adatlap változatszáma, utolsó belépés | A lejárat pontosan akkor kitöltött, ha a jelszó ideiglenes |
| Belépési számláló (új tábla) | a név vagy a hálózati cím lenyomata, hibák száma, címnél a hibák ideje, utolsó hiba, zárolás vége | Lenyomatonként egy sor. A régi sorok törölhetők |
| `audit_log` | sikeres és hibás belépés, zárolás, feloldás, kilépés, jelszócsere, felhasználó minden módosítása | Csak bővíthető **[K]**. Jelszó vagy lenyomata soha nem kerül bele |
| Jogosultság | `user.manage`, az `admin` szerepkörhöz | Migrációval |

Új tábla után a `02_app_grants.sql` is bővül.

## 6. Elfogadási kritériumok

**Belépés**

- **AC-90** Adott egy aktív felhasználó. Amikor helyes adatokkal belép, akkor új munkamenet-azonosítót kap, a régi azonosító érvénytelen, és a belépés naplózott.
- **AC-91** Adott egy létező, egy nem létező és egy inaktív felhasználónév. Amikor hibás belépést kísérelnek meg velük, akkor a válasz szövege és státusza azonos, és mindháromnál lefut egy jelszóellenőrzés. Az inaktív felhasználó helyes jelszóval is ugyanezt a választ kapja.
- **AC-92** Adott 4 hibás próbálkozás. Amikor az 5. is hibás, akkor a fiók 15 percre zárolódik, és közben a helyes jelszó is elutasított. 15 perc után vagy feloldás után a belépés sikerül.
- **AC-93** Adott 20 egyszerre küldött hibás próbálkozás egy névre. Amikor lefutnak, akkor legfeljebb 5 jelszóellenőrzés történik.
- **AC-94** Adott egy hálózati cím 30 hibás próbálkozással, különböző nevekkel. Amikor 15 percen belül újra próbálkozik, akkor elutasított; más címről a belépés sikerül.
- **AC-95** Adott külső címre mutató visszatérési paraméter. Amikor a felhasználó belép, akkor a kezdőlapra kerül.

**Munkamenet**

- **AC-96** Adott egy irodai és egy mobil munkamenet. Amikor 30, illetve 60 perc tevékenység nélkül eltelik, akkor a következő kérés 401. A háttérfrissítés nem hosszabbít.
- **AC-97** Adott egy folyamatosan használt munkamenet. Amikor a belépés óta 12 óra eltelt, akkor a következő kérés 401.
- **AC-98** Adott egy belépett felhasználó. Amikor az admin inaktiválja, vagy módosítja a szerepkörét vagy tulajdonosait, akkor a következő kérése már 401.
- **AC-99** Adott egy kilépett felhasználó. Amikor a korábbi sütijével küld kérést, akkor 401 a válasz.
- **AC-100** Adott egy lejárt munkamenetben elküldött készletmozgás. Amikor a dolgozó újra belép és ugyanazzal a `request_id`-val megismétli, akkor pontosan egyszer könyvelődik.

**Jelszó**

- **AC-101** Adott egy ideiglenes jelszóval belépett felhasználó. Amikor a jelszócserén és a kilépésen kívül bármely végpontot hív, akkor elutasított; csere után minden joga elérhető.
- **AC-102** Adott egy 72 óránál régebbi ideiglenes jelszó. Amikor belépnek vele, akkor a válasz megegyezik a hibás jelszóéval.
- **AC-103** Adott 11 karakteres, 72 bájtnál hosszabb, felhasználónevet tartalmazó, gyakori vagy a jelenlegivel egyező új jelszó. Amikor beállítanák, akkor mindegyik elutasított, érthető magyar indokkal.
- **AC-104** Adott egy két eszközön belépett felhasználó. Amikor az egyiken jelszót cserél, akkor ott új azonosítóval bent marad, a másikon 401 a válasz.
- **AC-105** Amikor bármely itt leírt művelet lefut, akkor jelszó, ideiglenes jelszó, jelszólenyomat és munkamenet-azonosító nem található sem a naplóban, sem az `audit_log` táblában.

**Felhasználók**

- **AC-106** Adott minden szerepkör. Amikor `user.manage` jog nélkül hívják a felhasználókezelés végpontjait, akkor 403 a válasz.
- **AC-107** Adott egyetlen aktív admin. Amikor inaktiválnák vagy elvennék a szerepkörét, akkor elutasított. Két admin egyidejű, egymást érintő inaktiválásánál legalább egy aktív marad.
- **AC-108** Amikor `owner_user` szerepkört más szerepkörrel együtt, vagy `owner_user`, illetve `purchaser` szerepkört tulajdonos nélkül mentenek, akkor elutasított.
- **AC-109** Adott két admin ugyanazon az adatlapon. Amikor mindketten mentenek, akkor a második ütközést jelző választ kap, és az első módosítása megmarad.

**Webes alapréteg**

- **AC-110** Adott minden állapotváltoztató végpont, a belépés is. Amikor CSRF-token nélkül vagy hibás tokennel hívják, akkor 403, és adat nem változik.
- **AC-111** Adott az útvonalak teljes listája. Amikor munkamenet nélkül hívják őket, akkor a belépőoldalakon kívül mindegyik elutasított. Teszt ellenőrzi, hogy minden végponthoz tartozik megadott jogosultság vagy kifejezett kivétel.
- **AC-112** Adott egy váratlan kivétel. Amikor bekövetkezik, akkor a válasz általános üzenetet és hibaazonosítót tartalmaz, SQL-t, fájlútvonalat és hívási vermet nem.
- **AC-113** Adott HTML-kódot tartalmazó megjelenített név. Amikor a lista megjeleníti, akkor szövegként látszik, és nem fut le.

## 7. Megvalósítás szakaszai

1. **Alapréteg és belépés:** útválasztás, munkamenet, CSRF, belépés, jelszócsere, az első admin létrehozása, felhasználókezelés a háttérben, `docs/api.md`.
2. **Képernyők:** belépés, jelszócsere, kezdőlap, felhasználók.

Mindkét szakasz zöld tesztekkel és biztonsági átnézéssel zárul **[K]**.

## 8. Döntések és nyitott kérdések

**Eldöntve, 2026-12-27 [K]:** felhasználónév és jelszó mobilon is; 30, illetve 60 perc tétlenség és 12 órás felső korlát; admin által adott ideiglenes jelszó, kötelező cserével; 5 hiba után 15 perc zárolás, admin által feloldható; legalább 12 karakteres jelszó, kötelező speciális karakter és rendszeres csere nélkül.

**Elérhetőség [K]:** a rendszer csak az internettől elzárt belső hálózaton működik, ezért kétlépcsős azonosítás nem kell. A HTTPS így is kötelező, a süti `Secure` jelzője miatt.

A specifikáció többi [J] jelű szabályát a megrendelő 2026-12-27-én elfogadta. Nyitott kérdés nincs.
