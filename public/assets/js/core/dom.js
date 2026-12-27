/**
 * Elem létrehozása. A szöveges gyerek mindig szövegcsomópont lesz, HTML-ként soha nem értelmeződik.
 * @param {string} tag
 * @param {Object<string, string|boolean>} attributes a true érték nélküli attribútumot jelent, a false kimarad
 * @param {...(Node|string)} children
 */
export function el(tag, attributes = {}, ...children) {
    const element = document.createElement(tag);
    for (const [name, value] of Object.entries(attributes)) {
        if (value !== false) {
            element.setAttribute(name, value === true ? '' : value);
        }
    }
    element.append(...children);
    return element;
}

let isLeaving = false;

/** Igaz: az oldal elhagyását a felület maga kezdeményezte. */
export const leavingByCode = () => isLeaving;

/** Átlépés másik oldalra. Soha nem teljesül, így a hívó gombja az oldal elhagyásáig inaktív marad. */
export function leave(url) {
    isLeaving = true;
    location.assign(url);
    return new Promise(() => {});
}

/** Újratöltés; a leave() párja, ugyanúgy soha nem teljesül. */
export function reload() {
    isLeaving = true;
    location.reload();
    return new Promise(() => {});
}

const timeFormat = new Intl.DateTimeFormat('hu-HU', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Europe/Budapest' });

export function localTime(utc) {
    return timeFormat.format(new Date(utc));
}

const dateFormat = new Intl.DateTimeFormat('hu-HU', { dateStyle: 'medium', timeZone: 'UTC' });

/** Naptári nap (2026-12-27) átszámítás nélkül. */
export function calendarDay(date) {
    return dateFormat.format(new Date(date));
}

const pieceFormat = new Intl.NumberFormat('hu-HU');

export const pieces = (quantity) => `${pieceFormat.format(quantity)} db`;
