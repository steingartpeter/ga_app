import { confirmAction } from '../core/dialog.js';
import { el, localTime, pieces } from '../core/dom.js';
import { createScanner } from './scan.js';
import {
    backLink, book, button, canAuthorize, clearSaid, facts, isOpen, read, recordId, say, sayError, setTitle,
    startScreen, TELL_AUTHORIZED,
} from './screen.js';

const PATH = `/api/packages/${recordId}`;
const SET_ASIDE = {
    ON_HOLD: 'Az áru visszatartott, nem tárolható be. Tegye félre.',
    DAMAGED: 'Az áru sérült, nem tárolható be. Tegye félre.',
};

let pack = null;
/** Az igazolt lépések. Egy helyen egyszerre egy cikk állhat, ezért könyvelés után a hely is újra beolvasandó. */
let place = null;
let current = null;

const { content, refresh } = startScreen({
    async load(get) {
        const [data, { receipts }] = await Promise.all([get(PATH), get(`${PATH}/receipts`)]);
        return { ...data, receipts };
    },
    render(data) {
        const wasBookable = pack !== null && canBook();
        pack = data;
        render();
        if (!wasBookable && canBook()) {
            nextStep();
        }
    },
});
const scanner = createScanner(content);
const canBook = () => pack.status === 'ARRIVED' && isOpen(pack.notice_status);

/* Átvételi hely → cikk → darabszám → állapot → igazolás */
const locationField = scanner.codeField({
    id: 'location',
    label: 'Átvételi hely',
    onScan(code) {
        place = code;
        nextStep();
    },
});
const itemField = scanner.codeField({
    id: 'item',
    label: 'Cikk',
    async onScan(code) {
        const item = await read(`${PATH}/item?${new URLSearchParams({ code })}`);
        current = { code, item };
        nextStep();
    },
    onError(error) {
        if (error.code !== 'ITEM_NOT_ON_NOTICE') {
            return {};
        }
        const code = itemField.input.value;
        if (error.details.known_item !== true) {
            return { action: { label: 'Ismeretlen áru jelzése', run: () => showUnknown(code) } };
        }
        return canAuthorize
            ? { action: { label: 'Tétel felvétele', run: () => addLine(code, error.details) } }
            : { text: `${error.message} ${TELL_AUTHORIZED}` };
    },
});
const quantityField = scanner.quantityField({ id: 'quantity', label: 'Megszámolt darabszám' });
const placeCard = el('div', { class: 'chosen' });
const itemCard = el('div', { class: 'chosen' });
const intact = el('input', { type: 'radio', name: 'status', id: 'status-available', value: 'AVAILABLE' });
const damaged = el('input', { type: 'radio', name: 'status', id: 'status-damaged', value: 'DAMAGED' });
intact.checked = true;
const statusField = el('fieldset', { class: 'field' }, el('legend', {}, 'Állapot'), el('div', { class: 'segments' },
    el('label', { class: 'choice', for: intact.id }, intact, 'Ép'),
    el('label', { class: 'choice', for: damaged.id }, damaged, 'Sérült')));
const confirmBar = el('div', { class: 'action-bar' }, button('Készletre vétel', () => receive(), 'button-main'));
const entry = el('div', { class: 'screen' }, placeCard, locationField.element, itemCard, itemField.element, quantityField.element, statusField, confirmBar);

/** Mindig az első hiányzó lépés látszik; ami már megvan, az összefoglalva marad fölötte. */
function nextStep() {
    renderSteps();
    if (place === null) {
        locationField.activate();
    } else if (current === null) {
        itemField.activate();
    } else {
        quantityField.activate();
        // Az állapot választója se maradjon a könyvelő gomb mögött.
        statusField.scrollIntoView({ block: 'nearest' });
    }
}

function renderSteps() {
    const isCounting = place !== null && current !== null;
    placeCard.hidden = place === null;
    locationField.element.hidden = place !== null;
    itemCard.hidden = current === null;
    itemField.element.hidden = place === null || current !== null;
    [quantityField.element, statusField, confirmBar].forEach((element) => { element.hidden = !isCounting; });
    if (place !== null) {
        placeCard.replaceChildren(el('p', {}, 'Átvételi hely', el('strong', {}, place)), button('Másik hely', () => {
            clearPlace();
            nextStep();
        }));
    }
    if (current !== null) {
        const { item } = current;
        itemCard.replaceChildren(
            el('p', {}, el('strong', {}, item.item_number), item.item_name),
            el('p', {}, `Várt: ${pieces(item.expected_quantity)}, eddig átvett: ${pieces(item.received_quantity)}`),
            button('Másik cikk', () => {
                clearItem();
                nextStep();
            }));
    }
}

function clearPlace() {
    place = null;
    locationField.clear();
}

/** A „Sérült” választás sem maradhat meg a következő tételre. */
function clearItem() {
    current = null;
    itemField.clear();
    quantityField.clear();
    intact.checked = true;
}

async function receive() {
    const quantity = quantityField.read();
    if (quantity === null) {
        return;
    }
    clearSaid();
    await bookReceipt({
        item_code: current.code,
        location: place,
        quantity,
        status: damaged.checked ? damaged.value : intact.value,
        surplus_confirmed: false,
    }, current.item);
}

/**
 * A kérés adatai az elküldéstől változatlanok: a többlet megerősítése pontosan azt könyveli, amit a dolgozó látott, akkor
 * is, ha a mezők közben módosultak.
 */
async function bookReceipt(receipt, item) {
    const { location, quantity, status } = receipt;
    const text = `${pieces(quantity)} ${item.item_number}`;
    const label = `${text}${status === damaged.value ? ', sérült' : ''}, ${location}, kolli: ${pack.package_number}`;
    try {
        await scanner.run(async () => {
            const { data, prefix } = await book(`${PATH}/receipts`, receipt, label);
            clearPlace();
            clearItem();
            await refresh();
            const aside = SET_ASIDE[data?.stock_status ?? recordedStatus(item, status)];
            say(`${prefix}${text} készletre véve: ${location}.${aside === undefined ? '' : ` ${aside}`}`, {
                kind: aside === undefined ? 'success' : 'warning',
            });
            if (canBook()) {
                nextStep();
            }
        });
    } catch (error) {
        await handleReceiptError(error, receipt, item);
    }
}

/** A válasz elveszett, és a művelet lemondáskor bizonyult rögzítettnek: a visszatartást a kolli friss adatai mutatják. */
function recordedStatus(before, status) {
    const now = pack.items.find(({ item_id: id }) => id === before.item_id);
    return now !== undefined && now.on_hold_quantity > before.on_hold_quantity ? 'ON_HOLD' : status;
}

async function handleReceiptError(error, receipt, item) {
    if (error.code === 'SURPLUS_NOT_CONFIRMED') {
        const { expected, total } = error.details;
        const isConfirmed = await confirmAction({
            title: 'Több a vártnál',
            text: `A várt mennyiség ${pieces(expected)}, ezzel ${pieces(total)} lenne. Számolja újra. Valóban ennyi érkezett?`,
            cancelLabel: 'Vissza a darabszámhoz',
            confirmLabel: 'Megerősítem a többletet',
        });
        if (isConfirmed) {
            // Módosított tartalom, ezért új művelet, új azonosítóval.
            await bookReceipt({ ...receipt, surplus_confirmed: true }, item);
        } else {
            nextStep();
        }
        return;
    }
    if (error.code?.startsWith('LOCATION_')) {
        locationField.input.value = receipt.location;
        place = null;
        renderSteps();
        locationField.reject(error);
    } else if (error.code === 'ITEM_NOT_ON_NOTICE' || error.code === 'ITEM_AMBIGUOUS') {
        itemField.input.value = receipt.item_code;
        current = null;
        renderSteps();
        itemField.reject(error);
    } else {
        sayError(error);
    }
    await refresh();
}

async function addLine(code, { item_number: number = code, item_name: name = '' }) {
    if (!await confirmAction({
        title: 'Tétel felvétele',
        text: `${number} ${name}: a cikk nem szerepel a kollin. Felveszi nulla várt mennyiséggel?`,
        confirmLabel: 'Tétel felvétele',
    })) {
        return;
    }
    clearSaid();
    try {
        await scanner.run(async () => {
            const { prefix } = await book(`${PATH}/lines`, { item_code: code }, `${number}, kolli: ${pack.package_number}`);
            say(`${prefix}A ${number} cikk felkerült a kollira.`, { kind: 'success' });
            await refresh();
            current = { code, item: await read(`${PATH}/item?${new URLSearchParams({ code })}`) };
            nextStep();
        });
    } catch (error) {
        sayError(error);
        await refresh();
    }
}

/* Ismeretlen áru jelzése */
const description = el('textarea', { id: 'description', rows: '4', maxlength: '500', 'aria-describedby': 'description-error' });
const descriptionError = el('p', { class: 'field-error', id: 'description-error', role: 'alert' });
const unknownQuantity = scanner.quantityField({ id: 'unknown-quantity', label: 'Darabszám' });
const unknown = el('section', { class: 'screen', hidden: true },
    el('h2', {}, 'Ismeretlen áru jelzése'),
    el('p', {}, 'Olyan árunál, amely nem azonosítható vagy nincs a törzsben. A jelzéstől a készlet nem változik.'),
    el('div', { class: 'field' }, el('label', { for: 'description' }, 'Leírás'), description, descriptionError),
    unknownQuantity.element,
    button('Mégse', () => {
        clearSaid();
        showEntry();
    }),
    el('div', { class: 'action-bar' }, button('Jelzés rögzítése', reportUnknown, 'button-main')));

function showUnknown(code) {
    clearSaid();
    description.value = code === '' ? '' : `Beolvasott kód: ${code}. `;
    descriptionError.textContent = '';
    unknownQuantity.clear();
    main.hidden = true;
    unknown.hidden = false;
    scanner.deactivate();
    description.focus();
}

function showEntry() {
    unknown.hidden = true;
    main.hidden = false;
    if (canBook()) {
        nextStep();
    }
}

async function reportUnknown() {
    const text = description.value.trim();
    descriptionError.textContent = text === '' ? 'Írja le az árut: felirat, méret, csomagolás.' : '';
    if (text === '') {
        description.focus();
        return;
    }
    const quantity = unknownQuantity.read();
    if (quantity === null) {
        return;
    }
    clearSaid();
    try {
        await scanner.run(async () => {
            const { prefix } = await book(`/api/notices/${pack.notice_id}/unknown-goods`, {
                description: text, quantity, package_id: pack.id,
            }, `${pieces(quantity)}, ${text.slice(0, 60)}, kolli: ${pack.package_number}`);
            await refresh();
            itemField.clear();
            showEntry();
            say(`${prefix}Jelzés rögzítve. Az árut elkülönítve tegye le.`, { kind: 'success' });
        });
    } catch (error) {
        sayError(error);
        await refresh();
    }
}

/* Adatok */
const FINISH = 'Átvétel befejezése';
const summary = el('div');
const shipmentButton = el('a', { class: 'button button-secondary' }, 'Vissza a szállítmányhoz');
const finishButton = el('a', { class: 'button' }, FINISH);
/* Többlet még érkezhet, ezért a könyvelés mezői a kész kollinál is megmaradnak. */
const complete = el('div', { class: 'message message-success next-step' },
    el('p', {}, 'A kolli minden sora kész.'), finishButton, shipmentButton);
const closedNote = el('p', { class: 'message' });
const unknownButton = button('Ismeretlen áru jelzése', () => showUnknown(''));
const items = el('ul', { class: 'entries' });
const receipts = el('ul', { class: 'entries' });
const receiptsTitle = el('summary', {});
const main = el('section', { class: 'screen' },
    summary, closedNote, complete, entry, unknownButton, el('h2', {}, 'Tételek'), items, el('details', {}, receiptsTitle, receipts));
content.append(main, unknown);

function render() {
    setTitle(`Kolli: ${pack.package_number}`);
    const left = pack.line_count - pack.received_line_count;
    const shipmentPath = `/m/shipments/${pack.shipment_id}`;
    const finishPath = `${shipmentPath}/finish`;
    const canFinish = pack.notice_status === 'RECEIVING';
    const isComplete = canFinish && pack.items.length > 0
        && pack.items.every((item) => item.received_quantity > 0 && item.received_quantity >= item.expected_quantity);
    complete.hidden = !isComplete;
    shipmentButton.href = shipmentPath;
    finishButton.href = finishPath;
    summary.replaceChildren(
        el('nav', { class: 'step-links', 'aria-label': 'Továbblépés' },
            backLink(shipmentPath, `Szállítmány: ${pack.shipment_number}`),
            ...(canFinish && !isComplete ? [el('a', { class: 'touch-link', href: finishPath }, `${FINISH} ›`)] : [])),
        facts([
            ['Tulajdonos', pack.owner_name],
            ['Haladás', `${pack.line_count} sorból ${pack.received_line_count} kész${left > 0 ? `, ${left} hátravan` : ''}`],
        ]));
    entry.hidden = !canBook();
    unknownButton.hidden = !canBook();
    closedNote.hidden = canBook();
    closedNote.textContent = isOpen(pack.notice_status)
        ? 'Ezt a kollit még nem vették át. Előbb olvassa be a szállítmány képernyőjén.'
        : 'A szállítmány átvétele már befejeződött, új könyvelés nem rögzíthető.';
    if (!canBook()) {
        scanner.deactivate();
        unknown.hidden = true;
        main.hidden = false;
    } else if (current !== null) {
        current.item = pack.items.find(({ item_id: id }) => id === current.item.item_id) ?? current.item;
        renderSteps();
    }
    items.replaceChildren(...pack.items.map(itemRow));
    if (pack.items.length === 0) {
        items.append(el('li', {}, 'A kollinak nincs felvett tétele.'));
    }
    receiptsTitle.textContent = `Könyvelések (${pack.receipts.length})`;
    receipts.replaceChildren(...pack.receipts.map(receiptRow));
}

function itemRow(item) {
    return el('li', {},
        el('strong', {}, item.item_number), el('span', {}, item.item_name),
        el('span', {}, `Várt: ${pieces(item.expected_quantity)}, átvett: ${pieces(item.received_quantity)}${
            item.damaged_quantity > 0 ? `, sérült: ${pieces(item.damaged_quantity)}` : ''}${
            item.on_hold_quantity > 0 ? `, visszatartott: ${pieces(item.on_hold_quantity)}` : ''}`),
        ...(item.origin === 'UNADVISED' ? [el('span', {}, 'Nem avizált tétel')] : []));
}

function receiptRow(receipt) {
    const states = { DAMAGED: ', sérült', ON_HOLD: ', visszatartott' };
    return el('li', {},
        el('strong', {}, `${pieces(receipt.quantity)} ${receipt.item_number}`),
        el('span', {}, `${receipt.location}${states[receipt.stock_status] ?? ''}`),
        el('span', {}, `${receipt.received_by}, ${localTime(receipt.received_at)}`),
        ...(receipt.corrected_at === null ? [] : [el('span', {}, `Javítva: ${localTime(receipt.corrected_at)}. ${receipt.correction_reason ?? ''}`)]));
}
