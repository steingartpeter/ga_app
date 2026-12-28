/*
 * A kipakolás, a betárolás, a jelzések, az új cikkek, az áthelyezések és a zárolások közös elemei: cikk, teendő, akadály,
 * szabad helyek.
 */
import { el, leave, pieces } from '../core/dom.js';
import { clearMessage, showError } from '../core/message.js';
import { ScanRejected } from './scan.js';
import { button, can, read } from './screen.js';

const SEARCH_DELAY_MS = 300;
const numbers = new Intl.NumberFormat('hu-HU');

/** @returns {HTMLElement[]} a cikk azonosítása egy kártyán */
export const itemLines = (item) => [
    el('p', { class: 'wide' }, el('strong', {}, item.item_number), item.item_name, el('span', { class: 'line' }, item.owner_name)),
];

/** A soron következő teendő, nagy betűvel. */
export const goal = (text, ...values) => el('div', { class: 'goal' }, el('p', {}, text), ...values.map((value) => el('strong', {}, value)));

const STOCK_STATUSES = { AVAILABLE: 'Ép', DAMAGED: 'Sérült', ON_HOLD: 'Visszatartott' };
export const stockStatus = (status) => STOCK_STATUSES[status] ?? status;

/** Zárolt helyről feloldás, máshonnan zárolás indul. */
export const blockName = (type) => (type === 'UNBLOCK' ? 'Feloldás' : 'Zárolás');
/** A zárolt oldal állapota: zárolásnál ilyen lesz, feloldásnál ilyen volt. */
export const blockedStatus = ({ type, source_status: source, target_status: target }) => stockStatus(type === 'UNBLOCK' ? source : target);

export function dimensionsText(dimensions) {
    if (dimensions === null) {
        return 'Nincs rögzítve';
    }
    const { length_mm: length, width_mm: width, height_mm: height, weight_g: weight } = dimensions;
    return `${[length, width, height].map((side) => numbers.format(side)).join(' × ')} mm, ${numbers.format(weight)} g`;
}

const REPORT_PERMISSIONS = ['putaway.report', 'putaway.resolve'];
const TRANSFER_PERMISSIONS = ['transfer.confirm', 'transfer.start', 'transfer.manage'];

/** A cikk minden mozgását megállító akadályok, az érintett jelzéssel vagy feladattal. */
export const isPaused = ({ code }) => code === 'ITEM_HAS_NO_FIT_REPORT' || code === 'ITEM_IN_TRANSFER';

/** @param {{code: string, message: string, details?: object}} problem akadály vagy a könyvelés hibája */
export const problemText = (problem) => (isPaused(problem) ? `A cikk mozgása szünetel. ${problem.message}` : problem.message);

/** @returns {{label: string, run: () => void}|null} az akadályt okozó jelzés vagy feladat megnyitása, ha a felhasználó láthatja */
export function problemAction({ code, details }) {
    if (code === 'ITEM_HAS_NO_FIT_REPORT' && details?.report_id !== undefined && REPORT_PERMISSIONS.some(can)) {
        return { label: 'Jelzés megnyitása', run: () => leave(`/m/no-fit/${details.report_id}`) };
    }
    if (code === 'ITEM_IN_TRANSFER' && details?.task_id !== undefined && TRANSFER_PERMISSIONS.some(can)) {
        return { label: 'Áthelyezés megnyitása', run: () => leave(`/m/transfers/${details.task_id}`) };
    }
    // A hibából nem derül ki, melyik feladat akadályoz: a nyitott zárolások listája mutatja meg.
    if (code === 'OPEN_TASK_ON_LOCATION' && can('stock.block')) {
        return { label: 'Nyitott zárolások', run: () => leave('/m/blocks') };
    }
    return null;
}

/** @returns {{label: string, run: () => void}|null} a kolli kipakolásának megnyitása, ha a felhasználó láthatja */
export const packageAction = (id) => (can('receipt.confirm')
    ? { label: 'Kolli megnyitása', run: () => leave(`/m/packages/${id}`) } : null);

/** Az akadály a képernyőn, a hozzá tartozó gombbal. */
export function problemBox(problem, text = problemText(problem)) {
    const action = problemAction(problem);
    return el('div', { class: 'message message-warning' }, el('p', {}, text), ...(action === null ? [] : [button(action.label, action.run)]));
}

/** „A-01-02: 40 db” soronként. */
export const placesText = (places) => places.map(({ barcode, quantity }) => `${barcode}: ${pieces(quantity)}`);

/**
 * A szabad standard helyek kereshető listája. Csak tájékoztat: a könyvelés újra ellenőrzi a helyet.
 * @param {((barcode: string) => void)|null} onPick null: a lista csak segítség, a helyet be kell olvasni
 * @returns {{element: HTMLElement, load: () => Promise<void>}} load: friss lista; a hibáját maga jelzi, soha nem dob
 */
export function freeLocations(onPick = null) {
    const search = el('input', { id: 'free-search', type: 'search', autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false', enterkeyhint: 'search' });
    const state = el('div', { role: 'status' });
    const list = el('ul', { class: 'free-list' });
    const element = el('details', { open: true },
        el('summary', {}, 'Szabad helyek'),
        el('div', { class: 'field' }, el('label', { for: 'free-search' }, 'Keresés a szabad helyek között'), search), state, list);
    let turn = 0;
    let timer = 0;

    async function load() {
        clearTimeout(timer);
        const own = ++turn;
        const text = search.value.trim();
        try {
            const { locations, total } = await read(`/api/locations/free?${new URLSearchParams({ q: text })}`);
            if (own !== turn) {
                return;
            }
            clearMessage(state);
            if (total === 0) {
                state.append(el('p', {}, text === '' ? 'Most nincs szabad standard hely.' : 'Nincs ilyen szabad hely.'));
            } else if (total > locations.length) {
                state.append(el('p', {}, `${numbers.format(total)} hely közül az első ${locations.length} látszik. Szűkítse a keresést.`));
            }
            list.replaceChildren(...locations.map((barcode) => el('li', {},
                onPick === null ? el('span', {}, barcode) : button(barcode, () => onPick(barcode)))));
        } catch (error) {
            if (own === turn) {
                list.replaceChildren();
                showError(state, error, { action: { label: 'Újra', run: load } });
            }
        }
    }

    search.addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(load, SEARCH_DELAY_MS);
    });
    search.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            load();
        }
    });
    return { element, load };
}

/**
 * Új célhely választása: beolvasással vagy a listából.
 * @param {{scanner: object, label: string, onPick: (barcode: string) => void}} options onPick: csak kiválasztás, nem könyvel
 * @returns {{element: HTMLElement, activate: () => void, reject: (barcode: string, error: Error) => void}} activate: üres mező
 *     és friss lista; reject: a könyvelés elutasította a helyet
 */
export function targetPicker({ scanner, label, onPick }) {
    const field = scanner.codeField({ id: 'new-target', label, onScan: async (code) => onPick(await findFree(code)) });
    const free = freeLocations(onPick);
    return {
        element: el('div', { class: 'screen' }, field.element, free.element),
        activate() {
            field.clear();
            field.activate();
            free.load();
        },
        reject(barcode, error) {
            field.input.value = barcode;
            field.reject(error);
            free.load();
        },
    };
}

async function findFree(code) {
    const wanted = code.trim();
    const { locations, total } = await read(`/api/locations/free?${new URLSearchParams({ q: wanted })}`);
    const found = locations.find((barcode) => barcode === wanted)
        ?? locations.find((barcode) => barcode.toLowerCase() === wanted.toLowerCase());
    if (found === undefined && total <= locations.length) {
        throw new ScanRejected(`A(z) ${wanted} nem szabad standard hely. Válasszon másikat.`);
    }
    return found ?? wanted;
}
