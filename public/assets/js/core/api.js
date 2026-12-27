/*
 * Minden kiszolgálói kérés ezen a modulon megy át: CSRF-fejléc és a token cseréje, időkorlát, egységes hibák, lejárt
 * munkamenet és a közben lecserélődött felhasználó. A token csak ebben a változóban él; tárolóba, címbe és konzolra nem
 * kerülhet.
 */
import { el, leave } from './dom.js';

const TIMEOUT_MS = 20_000;
const page = document.body.dataset;
const paths = page.surface === 'mobile'
    ? { login: '/m/login', password: '/m/password' }
    : { login: '/login', password: '/password' };

let csrfToken = readToken(document);
/** Igaz: a böngésző sütije már nem a lap felhasználójáé. */
let isLocked = false;
let signIn = () => leave(`${paths.login}?return=${encodeURIComponent(location.pathname)}`);

export class ApiError extends Error {
    /** @param {{code: string, status?: number, details?: object, outcomeUnknown?: boolean}} info */
    constructor(message, { code, status = 0, details = {}, outcomeUnknown = false }) {
        super(message);
        this.name = 'ApiError';
        this.code = code;
        this.status = status;
        this.details = details;
        /** Igaz: nem tudni, hogy a kiszolgáló végrehajtotta-e a módosítást. Ilyenkor tilos sikertelenséget közölni. */
        this.outcomeUnknown = outcomeUnknown;
    }
}

/**
 * Kérés a kiszolgálóhoz; a válasz data részét adja vissza, hibánál ApiError kivételt dob.
 *
 * Lejárt munkamenetnél a bejelentkezés után ugyanaz a kérés megy el újra, bájtra azonos törzzsel. Ez biztonságos: a 401
 * és a CSRF-hiba a művelet megkezdése előtt keletkezik.
 *
 * @param {{body?: object, background?: boolean, signIn?: boolean}} options background: időzítővel induló frissítés; nem
 *     tevékenység, és lejárt munkamenetnél sem kér jelszót. signIn: hamis értéknél a 401 hibaként a hívóé.
 */
export async function request(method, path, { body = {}, background = false, signIn: maySignIn = true } = {}) {
    const payload = method === 'GET' ? undefined : JSON.stringify(body);
    let tokenRenewed = false;
    for (;;) {
        assertSameUser();
        try {
            const data = await send(method, path, payload, background);
            // Egy másik kérés közben zárolhatta a lapot: adat már nem jelenhet meg, a módosítás viszont megtörtént.
            assertSameUser(method !== 'GET');
            // Olvasó kérés válaszából token soha nem kerül át: az a süti mostani, talán már más gazdájáé.
            if (method !== 'GET' && typeof data?.csrf_token === 'string') {
                csrfToken = data.csrf_token;
            }
            return data;
        } catch (error) {
            assertSameUser(error.outcomeUnknown === true);
            if (background || !(error instanceof ApiError)) {
                throw error;
            }
            if (error.code === 'UNAUTHENTICATED' && maySignIn) {
                await signIn();
            } else if (error.code === 'PASSWORD_CHANGE_REQUIRED') {
                await leave(`${paths.password}?return=${encodeURIComponent(location.pathname)}`);
            } else if (error.code === 'CSRF_INVALID' && !tokenRenewed) {
                tokenRenewed = true;
                csrfToken = await tokenOfSameUser() ?? fail(error);
            } else {
                throw error;
            }
        }
    }
}

/**
 * Belépés. Ha közben a süti elveszett vagy lecserélődött, új tokent kér, és egyszer újrapróbálja. A lap megkezdett
 * munkája közben csak a lap saját felhasználója léphet be újra.
 */
export async function login(username, password, returnTo = null) {
    const payload = JSON.stringify({ username, password, surface: page.surface, return_to: returnTo });
    let data;
    assertSameUser();
    try {
        data = await send('POST', '/api/login', payload);
    } catch (error) {
        if (error.code !== 'CSRF_INVALID') {
            throw error;
        }
        // Előbb a token, utána a süti gazdája: ha a kettő között más lép be, a token már érvénytelen.
        const token = await loginPageToken();
        csrfToken = (page.userId === undefined ? null : await tokenOfSameUser()) ?? token;
        data = await send('POST', '/api/login', payload);
    }
    if (page.userId !== undefined && String(data.user_id) !== page.userId) {
        lockPage();
    }
    csrfToken = data.csrf_token;
    return data;
}

/** Kilépés. Teljesül akkor is, ha a munkamenet már lejárt; hibánál lehet, hogy a munkamenet még él. */
export async function logout() {
    try {
        await request('POST', '/api/logout', { signIn: false });
    } catch (error) {
        if (error.code !== 'UNAUTHENTICATED') {
            throw error;
        }
    }
}

/** Mit tegyen a felület lejárt munkamenetnél. A függvény ígérete akkor teljesüljön, ha a kérés megismételhető. */
export function onSessionExpired(handler) {
    signIn = handler;
}

/** Igaz: a lapot egy másik felhasználó belépése miatt lezártuk, tartalma már nincs. */
export const isPageLocked = () => isLocked;

export const loginPath = paths.login;
export const passwordPath = paths.password;

async function send(method, path, payload, background = false) {
    const headers = { Accept: 'application/json' };
    if (method !== 'GET') {
        headers['Content-Type'] = 'application/json';
        headers['X-CSRF-Token'] = csrfToken;
    }
    if (page.userId !== undefined) {
        headers['X-Expected-User'] = page.userId;
    }
    if (background) {
        headers['X-Background-Refresh'] = '1';
    }
    const { status, text } = await exchange(path, { method, headers, body: payload }, method !== 'GET');
    let answer = null;
    try {
        answer = JSON.parse(text);
    } catch {
        // Nem az alkalmazás válaszolt, hanem például egy közbenső kiszolgáló.
    }
    if (answer?.error?.code === 'USER_CHANGED') {
        lockPage();
    }
    if (answer?.error) {
        throw new ApiError(answer.error.message, {
            ...answer.error,
            status,
            // Zárolási ütközésnél biztosan semmi nem változott; más kiszolgálóhiba a véglegesítés után is keletkezhetett.
            outcomeUnknown: method !== 'GET' && status >= 500 && answer.error.code !== 'BUSY_TRY_AGAIN',
        });
    }
    if (status < 200 || status > 299 || answer === null || !('data' in answer)) {
        throw noAnswer(method !== 'GET', status);
    }
    return answer.data;
}

/** A teljes válasz beolvasása is az időkorlátba tartozik. */
async function exchange(path, options, changesState) {
    try {
        const response = await fetch(path, {
            ...options,
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'error',
            signal: AbortSignal.timeout(TIMEOUT_MS),
        });
        return { status: response.status, text: await response.text() };
    } catch {
        throw noAnswer(changesState);
    }
}

function noAnswer(changesState, status = 0) {
    return new ApiError(
        changesState
            ? 'Nem érkezett válasz a kiszolgálótól, ezért nem tudni, hogy a művelet végbement-e.'
            : 'A kiszolgáló nem érhető el. Ellenőrizze a hálózatot, és próbálja újra.',
        { code: 'NO_ANSWER', status, outcomeUnknown: changesState },
    );
}

/**
 * Másik lapon történt újbóli belépés után a süti új tokenje, de csak akkor, ha a süti még a lap felhasználójáé.
 * @returns {Promise<string|null>} null: nincs élő munkamenet
 */
async function tokenOfSameUser() {
    let session;
    try {
        session = await send('GET', '/api/session', undefined, true);
    } catch (error) {
        if (error.code === 'PASSWORD_CHANGE_REQUIRED') {
            // A várt felhasználó ellenőrzése ezt megelőzi, tehát ő lépett be, ideiglenes jelszóval. Token a cseréig nem kérhető
            // le; a zárolt lap újratöltése a jelszócseréhez visz.
            lockPage();
        }
        if (error.code === 'UNAUTHENTICATED') {
            return null;
        }
        // Hálózati vagy kiszolgálóhiba: nem tudni, kié a süti, ezért új token sem vehető át.
        throw error;
    }
    if (String(session.user.id) !== page.userId) {
        lockPage();
    }
    return session.csrf_token;
}

const LOCKED = 'Ezen az eszközön közben újra beléptek, talán más felhasználóval. Ezen a lapon semmi nem menthető; töltse újra az oldalt.';

/**
 * Más munkamenetével ez a lap semmit nem küldhet és nem olvashat. A teljes tartalma eltűnik, a nyitott ablakokkal
 * együtt; csak az újratöltés marad.
 */
function lockPage() {
    if (!isLocked) {
        isLocked = true;
        showLock();
    }
    assertSameUser();
}

function showLock() {
    const reload = el('button', { type: 'button', class: 'button-main' }, 'Oldal újratöltése');
    reload.addEventListener('click', () => leave(location.pathname + location.search));
    // A fókusz nem a gombra kerül, különben egy szkennelés záró Entere elolvasás előtt újratöltené a lapot.
    const main = el('main', { id: 'content', tabindex: '-1' },
        el('h1', {}, 'Új belépés történt'),
        el('div', { class: 'message message-error', role: 'alert' }, el('p', {}, LOCKED)),
        reload);
    document.title = 'Raktári nyilvántartó';
    document.body.replaceChildren(main);
    main.focus();
}

/** @param {boolean} outcomeUnknown igaz: az éppen befejeződött módosítás megtörténhetett */
function assertSameUser(outcomeUnknown = false) {
    if (isLocked) {
        throw new ApiError(LOCKED, { code: 'USER_CHANGED', outcomeUnknown });
    }
}

/** A belépőoldal lekérése sütit is ad, ha nincs. */
async function loginPageToken() {
    const { text } = await exchange(paths.login, {}, false);
    return readToken(new DOMParser().parseFromString(text, 'text/html'));
}

function fail(error) {
    throw error;
}

function readToken(source) {
    return source.querySelector('meta[name="csrf-token"]')?.content ?? '';
}
