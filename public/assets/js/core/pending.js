/*
 * Ismételhető műveletek: minden készletet érintő kérés egyszer kap request_id azonosítót, és a végleges válaszig a
 * böngésző helyi tárolójában marad. Így elveszett válasz, újratöltés és bezárás után is ugyanaz a kérés ismételhető, és
 * nem könyvelődik kétszer. A mentett kérés a felhasználóhoz kötött; másnak nem jelenik meg. A felhasználó az ismétlés helyett le is
 * mondhat róla: ezt a kiszolgáló jegyzi fel, így az eredeti kérés késve sem könyvelődhet.
 *
 * Kérésenként egy tárolókulcs van, így két lap nem írja felül egymásét. A kérést mindig az a lap kezeli, amelyik a nevével
 * képzett böngészőzárat (Web Locks) tartja; a lap bezárásakor a zár magától felszabadul.
 */
import { ApiError, isPageLocked, request } from './api.js';
import { openDialog } from './dialog.js';
import { el, localTime } from './dom.js';
import { clearMessage, describe, showError, showMessage } from './message.js';

/**
 * A docs/spec-04-raktari-kepernyok.md 6.1 táblázatának request_id azonosítót fogadó címei és a művelet neve. A helyi
 * tároló tartalma nem megbízható: más cím onnan sem küldhető el, és a művelet fajtáját a cím mondja meg, nem a mentett
 * megnevezés.
 */
const OPERATIONS = Object.entries({
    'shipments': 'Kézi avizó felvétele',
    'shipments/ID/arrivals': 'Kolli átvétele',
    'shipments/ID/finish': 'Átvétel befejezése',
    'shipments/ID/close-not-arrived': 'Meg nem érkezett szállítmány lezárása',
    'shipments/ID/cancel': 'Szállítmány visszavonása',
    'packages/ID/undo-arrival': 'Kolli átvételének visszavonása',
    'packages/ID/receipts': 'Betárolás a kolliból',
    'packages/ID/done': 'Kolli készre jelentése',
    'packages/ID/reopen': 'Kipakolás folytatása',
    'packages/ID/lines': 'Tétel felvétele a kollira',
    'notices/ID/unknown-goods': 'Ismeretlen áru jelzése',
    'notices/ID/packages': 'Kolli felvétele',
    'notices/ID/close': 'Eltérés lezárása',
    'notices/ID/reopen': 'Avizó visszaadása átvételre',
    'notices/ID/cancel': 'Kézi avizó megszüntetése',
    'unknown-goods/ID/resolve': 'Ismeretlen áru jelzésének lezárása',
    'receipts/ID/correct': 'Átvétel javítása',
    'putaways': 'Betárolás új cikk helyről',
    'no-fit-reports': '„Nem fér el” jelzés',
    'no-fit-reports/ID/cancel': '„Nem fér el” jelzés visszavonása',
    'no-fit-reports/ID/resolve': '„Nem fér el” jelzés rendezése',
    'assignments': 'Standard hely kijelölése',
    'transfers': 'Áthelyezés indítása',
    'transfers/ID/pick-up': 'Áthelyezés felvétele',
    'transfers/ID/confirm': 'Áthelyezés igazolása',
    'transfers/ID/change-target': 'Áthelyezés célhelyének módosítása',
    'transfers/ID/previous-target-empty': 'Korábbi célhely ürességének igazolása',
    'transfers/ID/cancel': 'Áthelyezés lemondása',
    'blocks': 'Zárolás indítása',
    'unblocks': 'Feloldás indítása',
    'blocks/ID/confirm': 'Zárolás igazolása',
    'unblocks/ID/confirm': 'Feloldás igazolása',
    'blocks/ID/cancel': 'Zárolás vagy feloldás lemondása',
}).map(([path, name]) => ({ pattern: new RegExp(`^/api/${path.replace('ID', '[1-9][0-9]*')}$`), name }));
const operationName = (path) => OPERATIONS.find(({ pattern }) => pattern.test(path))?.name;

const UUID = /^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/;
/** A legkésőbbi időpont, amelyet a Date kezelni tud. */
const MAX_TIME = 8.64e15;

const userId = document.body.dataset.userId;
const PREFIX = `wms.pending.${userId}.`;
const UNKNOWN = 'Nem érkezett válasz, ezért nem tudni, hogy a művelet végbement-e. Ne kezdje elölről.';
/** A kiszolgáló nem döntött a műveletről; ugyanaz a kérés azonos azonosítóval ismételhető. */
const RETRYABLE = ['NO_ANSWER', 'INTERNAL_ERROR', 'BUSY_TRY_AGAIN'];
const NOT_REPEATABLE = 'A művelet nem ismételhető. Ellenőrizze a könyvelések listáját.';

/** A felhasználó lemondott az ismétlésről, és a kiszolgáló végleges választ adott. */
class RequestClosed extends ApiError {
    /** @param {boolean} isRecorded igaz: a művelet korábban már végbement */
    constructor(isRecorded) {
        super(isRecorded
            ? 'A művelet már rögzítve van.'
            : 'A művelet nem könyvelődött, és később sem fog. Ha szükséges, kezdje elölről.',
        { code: isRecorded ? 'REQUEST_ALREADY_RECORDED' : 'REQUEST_CANCELLED' });
        this.kind = isRecorded ? 'success' : 'info';
    }
}

/**
 * Új művelet elküldése. Az ígéret csak végleges válasznál teljesül: bizonytalan kimenetelnél és foglalt rendszernél a
 * modul saját ablaka kéri az ismétlést, addig a hívó képernyő foglalt marad. Módosított tartalomhoz új hívás kell.
 *
 * @param {string} path a POST végpont címe, az OPERATIONS lista szerint
 * @param {object} body a kérés tartalma, request_id nélkül
 * @param {string} label a művelet tárgya, például „12 db DEMO-100, R-01”; a fajtáját a cím adja
 * @returns {Promise<{data: object, isRepeated: boolean}>} isRepeated: a siker egy bizonytalan kimenetelű kérés ismétlésére
 *     érkezett. Hibánál ApiError, megjeleníthető szöveggel; a képernyő ilyenkor is töltse be újra az adatait.
 *     Lemondás után a kód REQUEST_CANCELLED (nem könyvelődött) vagy REQUEST_ALREADY_RECORDED (már rögzítve volt)
 */
export function submitOnce(path, body, label) {
    if (operationName(path) === undefined || hasSecret(body)) {
        throw new TypeError('Ez a kérés nem menthető és nem ismételhető.');
    }
    const requestId = crypto.randomUUID();
    const entry = { requestId, path, body: { ...body, request_id: requestId }, label, createdAt: Date.now() };
    return holding(entry, () => {
        save(entry);
        return settle(entry, false);
    });
}

/** A bejelentkezett felhasználó függő műveleteinek megnevezése, a többi lapon folyamatban lévőké is. */
export const pendingLabels = () => readAll().map(nameOf);

/**
 * Az előző oldalról maradt függő kérések felkínálása, egymás után. Amelyiket egy másik lap éppen kezeli, arra vár, és csak
 * akkor kínálja fel, ha az a lap eredmény nélkül bezárult.
 * @param {(result: {data?: object, error?: Error}) => void} onSettled egy művelet eredménye megvan, a képernyő adatai
 *     frissítendők
 */
export async function offerPending(onSettled = () => {}) {
    // Az egyik kérés várakozása nem tarthatja fel a többit, két ablak viszont nem nyílhat egyszerre.
    let queue = Promise.resolve();
    readAll().forEach((entry) => holding(entry, () => {
        queue = queue.then(() => offer(entry, onSettled));
        return queue;
    }));
}

async function offer(entry, onSettled) {
    if (isPageLocked() || localStorage.getItem(keyOf(entry)) === null) {
        return;
    }
    const place = document.getElementById('page-message');
    let result;
    try {
        result = await settle(entry, true);
        showMessage(place, `A művelet rögzítve van. ${nameOf(entry)}.`, { kind: 'success' });
    } catch (error) {
        result = { error };
        showError(place, error, { text: `${nameOf(entry)}. ${describe(error)}` });
    }
    if (!isPageLocked()) {
        onSettled(result);
    }
}

/**
 * A kérés küldése vagy visszavonása a végleges válaszig. A mentett kérés csak ilyenkor törlődik.
 * @param {boolean} isResumed igaz: korábbról maradt kérés, ezért előbb a felhasználó dönt
 */
async function settle(entry, isResumed) {
    const dialog = pendingDialog(entry, isResumed);
    /** Igaz: egy korábbi küldés eredménye ismeretlen. */
    let isUncertain = isResumed;
    try {
        let isWithdrawn = isResumed && !await dialog.ask(null, 'Nem tudni, hogy a művelet végbement-e. Ne kezdje elölről.', true);
        for (;;) {
            if (isWithdrawn) {
                const error = await withdraw(entry);
                isWithdrawn = !await dialog.ask(error, withdrawalText(error), isUncertain);
                continue;
            }
            try {
                const data = await request('POST', entry.path, { body: entry.body });
                forget(entry);
                return { data, isRepeated: isUncertain };
            } catch (error) {
                if (error.code === 'USER_CHANGED') {
                    // A lap zárolt. A biztosan végre nem hajtott kérés törölhető, a többi a gazdájára vár.
                    if (!isUncertain && !error.outcomeUnknown) {
                        forget(entry);
                    }
                    throw error;
                }
                if (!(error instanceof ApiError)) {
                    throw error;
                }
                isUncertain ||= error.outcomeUnknown;
                if (!RETRYABLE.includes(error.code)) {
                    throw finalError(entry, error, isUncertain);
                }
                isWithdrawn = !await dialog.ask(error, repeatText(error, isUncertain), isUncertain);
            }
        }
    } finally {
        dialog.close();
    }
}

function repeatText(error, isUncertain) {
    if (!isUncertain) {
        return `${describe(error)} A művelet nem könyvelődött.`;
    }
    return error.code === 'BUSY_TRY_AGAIN'
        ? 'A rendszer foglalt, ezért még nem tudni, hogy a művelet végbement-e. Ne kezdje elölről, próbálja újra.'
        : UNKNOWN;
}

/**
 * Lemondás az ismétlésről. Végleges válasznál RequestClosed kivételt dob.
 * @returns {Promise<ApiError>} a kiszolgáló még nem döntött, a kérés függőben marad
 */
async function withdraw(entry) {
    let answer;
    try {
        answer = await request('POST', '/api/requests/cancel', { body: { request_id: entry.requestId } });
    } catch (error) {
        if (error.code === 'REQUEST_ID_REUSED') {
            throw finalError(entry, error, true);
        }
        if (!(error instanceof ApiError) || error.code === 'USER_CHANGED') {
            throw error;
        }
        return error;
    }
    if (typeof answer.recorded !== 'boolean') {
        return new ApiError(UNKNOWN, { code: 'NO_ANSWER', outcomeUnknown: true });
    }
    forget(entry);
    throw new RequestClosed(answer.recorded);
}

function withdrawalText(error) {
    if (error.code === 'BUSY_TRY_AGAIN') {
        return 'A rendszer foglalt, a művelet még függőben van. Próbálja újra.';
    }
    return error.outcomeUnknown
        ? 'Nem érkezett válasz, ezért nem tudni, hogy a lemondás sikerült-e. Próbálja újra.'
        : `${describe(error)} A művelet függőben marad.`;
}

/** Végleges hiba: a mentett kérés törlődik, kivéve ha az ismétlés még a művelet vizsgálata előtt akadt el. */
function finalError(entry, error, isUncertain) {
    if (isUncertain && error.code === 'CSRF_INVALID') {
        return error;
    }
    forget(entry);
    // Elvett jogosultságnál vagy megszűnt címnél az ismétlés nem árulja el, hogy az első küldés végbement-e.
    if (error.code === 'REQUEST_ID_REUSED' || (isUncertain && ['FORBIDDEN', 'NOT_FOUND'].includes(error.code))) {
        error.message = NOT_REPEATABLE;
    } else if (isUncertain) {
        error.message += ' A művelet nem könyvelődött.';
    }
    return error;
}

/** A függő kérés ablaka: az első kérdésnél nyílik meg, és küldés közben is nyitva marad, inaktív gombokkal. */
function pendingDialog(entry, isResumed) {
    let opened = null;
    const message = el('div', { role: 'alert', 'data-form-message': true });
    const progress = el('p', { class: 'hint', role: 'status' });
    const repeat = el('button', { type: 'button', class: 'button-main' });
    const withdrawal = el('button', { type: 'button', class: 'button-secondary' }, 'Nem ismétlem meg');
    const quit = el('button', { type: 'button', class: 'button-secondary', 'data-logout': true }, 'Kilépés');
    const setBusy = (isBusy) => {
        [repeat, withdrawal, quit].forEach((button) => { button.disabled = isBusy; });
        progress.textContent = isBusy ? 'Küldés folyamatban…' : '';
    };
    const content = [el('p', {}, el('strong', {}, nameOf(entry)))];
    if (isResumed) {
        content.push(
            el('p', {}, `A művelet időpontja: ${localTime(entry.createdAt)}.`),
            el('p', {}, 'Mielőtt megismétli, nézze meg, nem végezte-e el már más.'),
        );
    }
    return {
        /**
         * @param {ApiError|null} error az utolsó kérés hibája, ha volt
         * @returns {Promise<boolean>} igaz: ismétlés, hamis: lemondás
         */
        ask(error, text, isUncertain) {
            clearMessage(message);
            showError(message, error ?? new ApiError(text, { code: 'NO_ANSWER' }), { text });
            repeat.textContent = isUncertain && error?.code !== 'BUSY_TRY_AGAIN' ? 'Ellenőrzés és ismétlés' : 'Újra';
            setBusy(false);
            opened ??= openDialog({
                title: 'Befejezetlen művelet',
                content: [...content, message, progress, el('div', { class: 'form' }, repeat, withdrawal, quit)],
                isDismissible: false,
            });
            // Nem gombra: egy szkennelés záró Entere nem dönthet a felhasználó helyett.
            opened.focusTitle();
            return new Promise((resolve) => {
                const choose = (isRepeated) => () => {
                    setBusy(true);
                    resolve(isRepeated);
                };
                repeat.onclick = choose(true);
                withdrawal.onclick = choose(false);
            });
        },
        close: () => opened?.close(),
    };
}

const nameOf = (entry) => `${operationName(entry.path)}: ${entry.label}`;
const keyOf = (entry) => PREFIX + entry.requestId;
const holding = (entry, work) => navigator.locks.request(keyOf(entry), work);
const forget = (entry) => localStorage.removeItem(keyOf(entry));

/** Mentés nélkül a kérés nem mehet el: elveszett válasz és újratöltés után nem lenne biztonságosan ismételhető. */
function save(entry) {
    try {
        localStorage.setItem(keyOf(entry), JSON.stringify(entry));
    } catch {
        throw new ApiError(
            'A művelet nem indult el, mert a böngésző nem tudta elmenteni az ismétléshez szükséges adatokat. Semmi nem '
            + 'könyvelődött. Töltse újra az oldalt; ha a hiba megmarad, szóljon az adminisztrátornak.',
            { code: 'STORAGE_FAILED' },
        );
    }
}

function readAll() {
    if (userId === undefined) {
        return [];
    }
    const entries = [];
    for (const key of Object.keys(localStorage).filter((name) => name.startsWith(PREFIX))) {
        try {
            const entry = JSON.parse(localStorage.getItem(key));
            if (keyOf(entry) === key && isValid(entry)) {
                entries.push(entry);
            }
        } catch {
            // Sérült bejegyzés: nem küldhető el, és nem akadályozhatja a többit.
        }
    }
    return entries.sort((a, b) => a.createdAt - b.createdAt);
}

function isValid({ requestId, path, body, label, createdAt }) {
    return UUID.test(requestId)
        && typeof path === 'string' && operationName(path) !== undefined
        && typeof body === 'object' && body !== null && !Array.isArray(body)
        && body.request_id === requestId && !hasSecret(body)
        && typeof label === 'string' && label !== ''
        && Number.isSafeInteger(createdAt) && createdAt > 0 && createdAt <= MAX_TIME;
}

/** Van-e a tartalom bármely szintjén jelszó- vagy tokenmező. */
function hasSecret(value) {
    return typeof value === 'object' && value !== null
        && Object.entries(value).some(([name, inner]) => /password|token/i.test(name) || hasSecret(inner));
}
