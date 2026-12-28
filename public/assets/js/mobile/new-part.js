import { request } from '../core/api.js';
import { el, leave, pieces } from '../core/dom.js';
import { createScanner, ScanRejected, signalError } from './scan.js';
import { backLink, book, button, can, clearSaid, read, recordId, say, sayError, startScreen } from './screen.js';
import { dimensionsText, freeLocations, goal, itemLines, placesText, problemBox } from './stock.js';

/** Hat számjegynél a beolvasott vonalkód már nem látszik méretnek. */
const DIMENSION = /^[1-9]\d{0,5}$/;
const DIMENSIONS = [['length_mm', 'Hossz (mm)'], ['width_mm', 'Szélesség (mm)'], ['height_mm', 'Magasság (mm)'], ['weight_g', 'Súly (g)']];

let part = null;
/** Az űrlap megnyitásakor látott méretek, vagy undefined, ha az űrlap zárva van. */
let previous;
let source = null;
let itemCode = null;

const { content, refresh } = startScreen({
    load: (get) => get(`/api/new-parts/${recordId}`),
    render(data) {
        const isFirst = part === null;
        const wasPlaceable = !isFirst && canPlace();
        part = data;
        // A beolvasott helyről közben elvitték az árut: a cikk és a célhely lépése sem maradhat meg.
        const isSourceGone = source !== null && !part.locations.some(({ barcode }) => barcode === source.barcode);
        if (isSourceGone) {
            clearSteps();
        }
        if (isFirst && part.dimensions === null && part.standard_location === null) {
            openForm();
        } else if (isFirst || isSourceGone || wasPlaceable !== canPlace()) {
            nextStep();
        } else {
            render();
        }
    },
});
const scanner = createScanner(content);
const canPlace = () => part.standard_location === null && part.dimensions !== null && part.obstacle === null && part.locations.length > 0;

/* 1. Méretek */
const inputs = Object.fromEntries(DIMENSIONS.map(([name]) => [name, el('input', {
    id: name, type: 'text', inputmode: 'numeric', enterkeyhint: 'next', autocomplete: 'off', 'aria-describedby': `${name}-error`,
})]));
const errors = Object.fromEntries(DIMENSIONS.map(([name]) => [name, el('p', { class: 'field-error', id: `${name}-error`, role: 'alert' })]));
const conflict = el('div', { role: 'alert' });
const closeButton = button('Mégse', () => {
    clearSaid();
    closeForm();
});
const form = el('section', { class: 'screen' },
    el('h2', {}, '1. Méretek'),
    conflict,
    el('div', { class: 'field-pairs' }, ...DIMENSIONS.map(([name, label]) => el('div', { class: 'field' }, el('label', { for: name }, label), inputs[name], errors[name]))),
    closeButton,
    el('div', { class: 'action-bar' }, button('Méretek mentése', save, 'button-main')));
Object.values(inputs).forEach((input, index, all) => input.addEventListener('keydown', (event) => {
    if (event.key === 'Enter') {
        event.preventDefault();
        (all[index + 1] ?? form.querySelector('.button-main')).focus();
    }
}));

function openForm() {
    previous = part.dimensions;
    conflict.replaceChildren();
    DIMENSIONS.forEach(([name]) => {
        inputs[name].value = previous?.[name] ?? '';
        setError(name, '');
    });
    nextStep();
}

function closeForm() {
    previous = undefined;
    nextStep();
}

function setError(name, text) {
    errors[name].textContent = text;
    inputs[name].toggleAttribute('aria-invalid', false);
    if (text !== '') {
        inputs[name].setAttribute('aria-invalid', 'true');
    }
}

async function save() {
    clearSaid();
    DIMENSIONS.forEach(([name]) => setError(name, DIMENSION.test(inputs[name].value.trim()) ? '' : '1 és 999 999 közötti egész szám.'));
    const wrong = DIMENSIONS.find(([name]) => errors[name].textContent !== '');
    if (wrong !== undefined) {
        signalError();
        inputs[wrong[0]].focus();
        inputs[wrong[0]].select();
        return;
    }
    const values = Object.fromEntries(DIMENSIONS.map(([name]) => [name, Number(inputs[name].value.trim())]));
    try {
        await scanner.run(async () => {
            const { dimensions } = await request('PUT', `/api/items/${recordId}/dimensions`, { body: { ...values, previous } });
            previous = undefined;
            part = { ...part, dimensions };
            await refresh();
            nextStep();
            say('Méretek mentve.', { kind: 'success' });
        });
    } catch (error) {
        if (error.code !== 'CONCURRENT_CHANGE') {
            sayError(error);
            return;
        }
        signalError();
        previous = error.details.dimensions;
        await refresh();
        conflict.replaceChildren(el('div', { class: 'message message-warning' },
            el('p', {}, `Közben más módosította: ${dimensionsText(previous)}. A mentés ezt felülírja.`),
            ...(previous === null ? [] : [button('Maradjon a mostani', closeForm)])));
    }
}

/* 2. Hely kijelölése: új cikk helye → cikk → szabad standard hely */
const sourceField = scanner.codeField({
    id: 'source',
    label: 'Új cikk helye',
    onScan(code) {
        clearSaid();
        source = part.locations.find(({ barcode }) => barcode === code.trim()) ?? null;
        if (source === null) {
            throw new ScanRejected(`A cikk nem itt áll. A helye: ${placesText(part.locations).join(', ')}.`);
        }
        nextStep();
    },
});
const itemField = scanner.codeField({
    id: 'item',
    label: 'Cikk',
    async onScan(code) {
        clearSaid();
        try {
            await read(`/api/new-parts/${recordId}/item?${new URLSearchParams({ source: source.barcode, code })}`);
        } catch (error) {
            // Közben más kijelölhette a cikk helyét, vagy elvihette innen az árut.
            await refresh();
            if (canPlace() && source !== null) {
                throw error;
            }
            sayError(error);
            return;
        }
        itemCode = code;
        nextStep();
    },
});
const targetField = scanner.codeField({
    id: 'target',
    label: 'Szabad standard hely: a beolvasás kijelöli',
    submitLabel: 'Hely kijelölése',
    onScan: (code) => assign(code),
});
// A kijelölés mezői alatt áll: a méretek javítása ritkább teendő.
const dimensionsButton = button('Méretek javítása', () => {
    clearSaid();
    openForm();
});
const itemCard = el('div', { class: 'chosen' });
const notes = el('div', { class: 'screen' });
const task = el('div');
const restart = button('Elölről', () => {
    clearSaid();
    clearSteps();
    nextStep();
});
const free = freeLocations();
const place = el('section', { class: 'screen' },
    task, sourceField.element, itemField.element, targetField.element, restart, free.element);
content.append(backLink('/m/new-parts', 'Új cikkek'), itemCard, notes, form, place, dimensionsButton);

function clearSteps() {
    source = null;
    itemCode = null;
    [sourceField, itemField, targetField].forEach((field) => field.clear());
}

function render() {
    const isEditing = previous !== undefined;
    itemCard.replaceChildren(...itemLines(part), ...(isEditing ? [] : [
        el('p', { class: 'wide' }, dimensionsText(part.dimensions))]));
    dimensionsButton.hidden = isEditing || source !== null;
    dimensionsButton.textContent = part.dimensions === null ? 'Méretek megadása' : 'Méretek javítása';
    notes.replaceChildren();
    if (part.standard_location !== null) {
        notes.append(goal('A cikk standard helye:', part.standard_location), ...leftovers());
    } else if (part.obstacle !== null) {
        notes.append(problemBox(part.obstacle));
    } else if (part.locations.length === 0) {
        notes.append(el('p', { class: 'message' }, 'A cikkből már nincs áru új cikk helyen.'));
    }
    notes.hidden = !notes.hasChildNodes();
    if (source !== null) {
        source = part.locations.find(({ barcode }) => barcode === source.barcode) ?? source;
    }
    task.replaceChildren(source === null
        ? goal('2. Hely kijelölése. Az áru itt van:', ...placesText(part.locations))
        : goal('A teljes mennyiség átkerül:', `${source.barcode}: ${pieces(source.quantity)}`));
}

function leftovers() {
    if (part.locations.length === 0) {
        return [];
    }
    const text = part.locations.map(({ barcode, quantity }) => `${pieces(quantity)} vár a(z) ${barcode} helyen`).join(', ');
    return [el('div', { class: 'message message-warning' }, el('p', {}, `Még ${text}, betárolással vigye a kijelölt helyre.`),
        ...(can('putaway.confirm') ? [button('Betárolás', () => leave('/m/putaway'))] : []))];
}

function nextStep() {
    const isEditing = previous !== undefined;
    const isPlacing = !isEditing && canPlace();
    render();
    form.hidden = !isEditing;
    closeButton.hidden = part.dimensions === null;
    place.hidden = !isPlacing;
    sourceField.element.hidden = source !== null;
    itemField.element.hidden = source === null || itemCode !== null;
    targetField.element.hidden = source === null || itemCode === null;
    free.element.hidden = targetField.element.hidden;
    restart.hidden = source === null;
    if (isPlacing) {
        if (source === null) {
            sourceField.activate();
        } else if (itemCode === null) {
            itemField.activate();
        } else {
            targetField.activate();
            free.load();
        }
        return;
    }
    scanner.deactivate();
    if (isEditing) {
        (Object.values(inputs).find((input) => input.value === '') ?? inputs.length_mm).focus();
    }
}

async function assign(code) {
    clearSaid();
    const text = `${pieces(source.quantity)} ${part.item_number}`;
    const from = source.barcode;
    try {
        const { prefix } = await book('/api/assignments', { source: from, item_code: itemCode, target: code }, `${text}, ${from} → ${code}`);
        clearSteps();
        await refresh();
        say(`${prefix}${text} áthelyezve, a cikk standard helye: ${code}.`, { kind: 'success' });
    } catch (error) {
        const scanned = itemCode;
        await refresh();
        if (!canPlace() || source === null) {
            sayError(error);
        } else if (error.code === 'WRONG_ITEM' || error.code === 'ITEM_NOT_FOUND' || error.code === 'ITEM_AMBIGUOUS' || error.code === 'INSUFFICIENT_STOCK') {
            // A cikk mezőjébe más áru kódját olvasták.
            itemCode = null;
            targetField.clear();
            nextStep();
            itemField.input.value = scanned;
            itemField.reject(error);
        } else {
            free.load();
            throw error;
        }
    }
}
