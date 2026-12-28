/*
 * A mobil raktári képernyők közös váza: betöltés, hibaállapot, háttérfrissítés, könyvelés. A kiszolgáló csak a keretet
 * adja, az adat JSON-végpontról jön.
 */
import { request } from '../core/api.js';
import { el, localTime } from '../core/dom.js';
import { isTextField } from '../core/keys.js';
import { clearMessage, describe, showError, showMessage } from '../core/message.js';
import { startPage } from '../core/page.js';
import { submitOnce } from '../core/pending.js';
import { startRelogin } from './relogin.js';
import { reveal, signalError } from './scan.js';

const REFRESH_MS = 60_000;
const screen = document.getElementById('screen');
const pageMessage = document.getElementById('page-message');

/** A képernyő tárgyának azonosítója, és a kényelmi jogosultságjelző; a jogot a kiszolgáló ellenőrzi. */
export const recordId = screen.dataset.id;
/** A felület csak elrejt: a jogot a kiszolgáló minden kérésnél ellenőrzi. A sablon csak a képernyőn használt jogokat adja át. */
const permissions = (screen.dataset.can ?? '').split(' ');
export const can = (permission) => permissions.includes(permission);
/** Kolli és tétel felvétele. */
export const canAuthorize = can('inbound.authorize');

export const TELL_AUTHORIZED = 'Szóljon a trouble shooternek vagy a raktárvezetőnek.';

/** Várt vagy folyamatban lévő avizó: csak ilyenre könyvelhető átvétel. */
export const isOpen = (status) => status === 'ANNOUNCED' || status === 'RECEIVING';

const NOTICE_STATUSES = {
    ANNOUNCED: 'Várt',
    RECEIVING: 'Folyamatban',
    DISCREPANCY: 'Eltérés: a jogosult döntésére vár',
    CLOSED: 'Lezárva',
    CANCELLED: 'Visszavonva',
};
export const noticeStatus = (status) => NOTICE_STATUSES[status] ?? status;

/**
 * @param {{load?: (get: (path: string) => Promise<object>) => Promise<object>, render: (data: object) => void}} options
 *     load: elhagyható, ha a képernyő egy beolvasással kezdődik; render: csak változott adatnál fut le; a dolgozó által kitöltött mezőkhöz nem nyúlhat
 * @returns {{content: HTMLElement, refresh: () => Promise<boolean>}} content: az első sikeres betöltésig rejtett; refresh:
 *     friss adatok; hamis, ha nem sikerült, és ezt a képernyő már jelezte
 */
export function startScreen({ load = async () => null, render }) {
    const state = el('div', { role: 'status' }, el('p', {}, 'Betöltés…'));
    const content = el('div', { class: 'screen', hidden: true });
    screen.replaceChildren(state, content);
    let shown = null;
    let loadedAt = 0;
    let turn = 0;
    let isLoading = false;
    /** Művelet közben a háttérben érkező adat a dolgozó alól cserélné ki a beolvasott lépéseket. */
    const isBusy = () => content.getAttribute('aria-busy') === 'true';

    async function refresh({ background = false } = {}) {
        const own = ++turn;
        isLoading = true;
        try {
            const data = await load((path) => request('GET', path, { background }));
            if (own !== turn || (background && isBusy())) {
                return false;
            }
            loadedAt = Date.now();
            clearMessage(state);
            content.hidden = false;
            const text = JSON.stringify(data);
            if (text !== shown) {
                shown = text;
                render(data);
            }
            return true;
        } catch (error) {
            if (own !== turn || (background && isBusy())) {
                return false;
            }
            if (shown === null) {
                showError(state, error, error.code === 'CSRF_INVALID' ? {} : { action: { label: 'Újra', run: retry } });
            } else if (error.code !== 'USER_CHANGED') {
                showMessage(state, `Az adatok nem frissültek, ${localTime(loadedAt)} óta változhattak. ${describe(error)}`, {
                    kind: 'warning', action: { label: 'Frissítés', run: () => refresh() },
                });
            }
            return false;
        } finally {
            if (own === turn) {
                isLoading = false;
            }
        }
    }

    function retry() {
        state.replaceChildren(el('p', {}, 'Betöltés…'));
        refresh();
    }

    /** Rejtett lapon, folyamatban lévő betöltés és művelet mellett kimarad. */
    function refreshIfOld() {
        if (!document.hidden && !isLoading && !isBusy() && shown !== null && Date.now() - loadedAt >= REFRESH_MS) {
            refresh({ background: true });
        }
    }

    startPage({ onPendingSettled: () => refresh() });
    startRelogin();
    refresh();
    setInterval(refreshIfOld, REFRESH_MS / 12);
    document.addEventListener('visibilitychange', refreshIfOld);
    return { content, refresh: () => refresh() };
}

/** Az utolsó művelet eredménye a képernyő tetején. */
export function say(text, options) {
    showMessage(pageMessage, text, options);
    keepFieldVisible();
}

/** A hosszú üzenet lejjebb tolja a tartalmat: a kitöltendő mező maradjon a látható részen. */
function keepFieldVisible() {
    if (isTextField(document.activeElement)) {
        reveal(document.activeElement);
    }
}

export function sayError(error, options) {
    if (error.kind === undefined) {
        signalError();
    }
    showError(pageMessage, error, options);
    keepFieldVisible();
}

/** A képernyő közben kért adata; a dolgozó kérte, ezért lejáratkor jelszót kér. */
export const read = (path) => request('GET', path);

export const clearSaid = () => clearMessage(pageMessage);

/**
 * Könyvelés. A lemondáskor derült ki, hogy a művelet már rögzítve van: ez is siker, de a válasz adatai hiányoznak.
 * @returns {Promise<{data: object|null, prefix: string}>} prefix: az ismétléssel tisztázott siker szövegének eleje
 */
export async function book(path, body, label) {
    try {
        const { data, isRepeated } = await submitOnce(path, body, label);
        return { data, prefix: isRepeated ? 'A művelet rögzítve van. ' : '' };
    } catch (error) {
        if (error.code === 'REQUEST_ALREADY_RECORDED') {
            return { data: null, prefix: 'A művelet már rögzítve van. ' };
        }
        throw error;
    }
}

/** A kolli haladása: „12 sorból 8 betárolva, 4 hátravan.” */
export function lineProgress({ line_count: count, received_line_count: received }) {
    const left = count - received;
    return count === 0 ? 'Nincs felvett tétele.' : `${count} sorból ${received} betárolva${left > 0 ? `, ${left} hátravan` : ''}.`;
}

/** @param {[string, string|null][]} rows az érték nélküli sor kimarad */
export function facts(rows) {
    return el('dl', { class: 'facts' }, ...rows.filter(([, value]) => value !== null && value !== '')
        .map(([name, value]) => el('div', {}, el('dt', {}, name), el('dd', {}, value))));
}

export function setTitle(text) {
    document.querySelector('h1').textContent = text;
}

export function button(label, run, className = 'button-secondary') {
    const element = el('button', { type: 'button', class: className }, label);
    element.addEventListener('click', run);
    return element;
}

export const backLink = (href, label) => el('a', { class: 'touch-link', href }, `‹ ${label}`);

/** Lapozó a címben lévő page szerint; egyetlen oldalnál rejtett. */
export function showPager(nav, { page, size, total }) {
    const last = Math.max(1, Math.ceil(total / size));
    nav.hidden = last === 1 && page === 1;
    nav.replaceChildren(
        ...(page > 1 ? [pageLink(Math.min(page - 1, last), 'Előző')] : []),
        el('span', {}, `${page}. oldal, összesen ${last}`),
        ...(page < last ? [pageLink(page + 1, 'Következő')] : []),
    );
}

export function pageNumber() {
    const page = new URLSearchParams(location.search).get('page') ?? '1';
    return /^[1-9]\d{0,5}$/.test(page) ? page : '1';
}

function pageLink(page, label) {
    const query = new URLSearchParams(location.search);
    query.set('page', page);
    return el('a', { class: 'button button-secondary', href: `?${query}` }, label);
}
