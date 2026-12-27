/*
 * A mobil raktári képernyők közös váza: betöltés, hibaállapot, háttérfrissítés, könyvelés. A kiszolgáló csak a keretet
 * adja, az adat JSON-végpontról jön.
 */
import { request } from '../core/api.js';
import { el, localTime } from '../core/dom.js';
import { clearMessage, describe, showError, showMessage } from '../core/message.js';
import { startPage } from '../core/page.js';
import { submitOnce } from '../core/pending.js';
import { startRelogin } from './relogin.js';
import { signalError } from './scan.js';

const REFRESH_MS = 60_000;
const screen = document.getElementById('screen');
const pageMessage = document.getElementById('page-message');

/** A képernyő tárgyának azonosítója, és a kényelmi jogosultságjelző; a jogot a kiszolgáló ellenőrzi. */
export const recordId = screen.dataset.id;
export const canAuthorize = 'authorize' in screen.dataset;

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
 * @param {{load: (get: (path: string) => Promise<object>) => Promise<object>, render: (data: object) => void}} options
 *     render: csak változott adatnál fut le; a dolgozó által kitöltött mezőkhöz nem nyúlhat
 * @returns {{content: HTMLElement, refresh: () => Promise<boolean>}} content: az első sikeres betöltésig rejtett; refresh:
 *     friss adatok; hamis, ha nem sikerült, és ezt a képernyő már jelezte
 */
export function startScreen({ load, render }) {
    const state = el('div', { role: 'status' }, el('p', {}, 'Betöltés…'));
    const content = el('div', { class: 'screen', hidden: true });
    screen.replaceChildren(state, content);
    let shown = null;
    let loadedAt = 0;
    let turn = 0;
    let isLoading = false;

    async function refresh({ background = false } = {}) {
        const own = ++turn;
        isLoading = true;
        try {
            const data = await load((path) => request('GET', path, { background }));
            if (own !== turn) {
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
            if (own !== turn) {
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

    /** Rejtett lapon és folyamatban lévő betöltés mellett kimarad. */
    function refreshIfOld() {
        if (!document.hidden && !isLoading && shown !== null && Date.now() - loadedAt >= REFRESH_MS) {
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
}

export function sayError(error, options) {
    if (error.kind === undefined) {
        signalError();
    }
    showError(pageMessage, error, options);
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
