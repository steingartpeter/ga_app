import { el, pieces } from '../core/dom.js';
import { createScanner, ScanRejected } from './scan.js';
import { book, button, clearSaid, read, say, startScreen } from './screen.js';
import { goal, itemLines, problemBox, problemText } from './stock.js';

const DISCONTINUED = 'A cikk kivezetett, nem tárolható be.';

/** Az igazolt lépések: az új cikk hely tartalma, majd a beolvasott cikk célja és az elvitt darabszám. */
let source = null;
let current = null;
let isCounting = false;

const { content } = startScreen({ render: () => nextStep() });
const scanner = createScanner(content);

const readSource = (barcode) => read(`/api/stock/location?${new URLSearchParams({ barcode })}`);
const readTarget = (code) => read(`/api/putaway/target?${new URLSearchParams({ source: source.barcode, code })}`);

const sourceField = scanner.codeField({
    id: 'source',
    label: 'Új cikk hely, ahonnan az árut viszi',
    async onScan(code) {
        clearSaid();
        const place = await readSource(code);
        if (place.type !== 'NEW_PART') {
            throw new ScanRejected(`A(z) ${place.barcode} nem új cikk hely.`);
        }
        if (place.stock.length === 0) {
            throw new ScanRejected(`A(z) ${place.barcode} helyen nincs áru.`);
        }
        source = place;
        nextStep();
    },
});
const itemField = scanner.codeField({
    id: 'item',
    label: 'Cikk',
    async onScan(code) {
        clearSaid();
        const target = await readTarget(code);
        current = { code, target, quantity: target.free_quantity };
        nextStep();
    },
});
const quantityField = scanner.quantityField({ id: 'quantity', label: 'Hány darabot visz?', onEnter: () => takeQuantity() });
const targetField = scanner.codeField({
    id: 'target',
    label: 'Célhely: a beolvasás könyvel',
    submitLabel: 'Betárolás',
    onScan: (code) => putAway(code),
});

const sourceCard = el('div', { class: 'chosen' });
const stockList = el('ul', { class: 'entries' });
const itemCard = el('div', { class: 'chosen' });
const task = el('div');
const quantityBar = el('div', { class: 'action-bar' }, button('Rendben', takeQuantity, 'button-main'));
content.append(sourceCard, sourceField.element, itemCard, itemField.element, stockList, task, targetField.element,
    quantityField.element, quantityBar);

/** Mindig az első hiányzó lépés látszik. */
function nextStep() {
    const isStopped = current !== null && current.target.obstacle !== null;
    const steps = [
        [sourceField, source === null],
        [itemField, source !== null && current === null],
        [quantityField, isCounting],
        [targetField, current !== null && !isStopped && !isCounting],
    ];
    steps.forEach(([field, isShown]) => { field.element.hidden = !isShown; });
    // A cikk után a hely a cikk kártyáján áll; akadálynál a dolgozó másik helyet is választhat.
    sourceCard.hidden = source === null || (current !== null && !isStopped);
    stockList.hidden = source === null || current !== null;
    itemCard.hidden = current === null;
    task.hidden = current === null || isCounting;
    quantityBar.hidden = !isCounting;
    if (source !== null) {
        sourceCard.replaceChildren(el('p', {}, 'Új cikk hely', el('strong', {}, source.barcode)), button('Másik hely', () => {
            clearSaid();
            clearSource();
            nextStep();
        }));
        stockList.replaceChildren(...source.stock.map(stockRow));
    }
    if (current !== null) {
        showItem(isStopped);
    }
    if (isCounting) {
        quantityField.input.value = current.quantity;
    }
    const field = steps.find(([, isShown]) => isShown)?.[0];
    if (field === undefined) {
        scanner.deactivate();
    } else {
        field.activate();
    }
}

function showItem(isStopped) {
    const { target, quantity } = current;
    itemCard.replaceChildren(
        ...itemLines(target),
        el('p', { class: 'wide' }, `Innen: ${source.barcode}, ${isStopped || isCounting
            ? `szabad: ${pieces(target.free_quantity)}` : `elviszi: ${pieces(quantity)}`}`),
        el('div', { class: 'chosen-actions' },
            ...(isStopped || isCounting ? [] : [button('Darabszám', () => {
                clearSaid();
                isCounting = true;
                nextStep();
            })]),
            button('Másik cikk', () => {
                clearSaid();
                clearItem();
                nextStep();
            })));
    task.replaceChildren(isStopped ? problemBox(target.obstacle, obstacleText(target)) : goal('Vigye ide:', target.target));
}

function obstacleText({ item_status: status, obstacle }) {
    if (status === 'DISCONTINUED') {
        return DISCONTINUED;
    }
    return obstacle.code === 'ITEM_HAS_NO_LOCATION' ? 'A helyét a trouble shooternek kell kijelölnie.' : problemText(obstacle);
}

function stockRow(row) {
    const isPartlyFree = row.free_quantity < row.quantity;
    return el('li', {},
        el('strong', {}, row.item_number), el('span', {}, row.item_name),
        el('span', {}, `${pieces(row.quantity)}, ${row.owner_name}`),
        ...(row.item_status === 'DISCONTINUED' ? [el('span', {}, DISCONTINUED)] : []),
        ...(isPartlyFree ? [el('span', {}, `Ebből szabad: ${pieces(row.free_quantity)}`)] : []));
}

function clearSource() {
    source = null;
    sourceField.clear();
    clearItem();
}

function clearItem() {
    current = null;
    isCounting = false;
    [itemField, quantityField, targetField].forEach((field) => field.clear());
}

function takeQuantity() {
    const quantity = quantityField.read();
    if (quantity === null) {
        return;
    }
    if (quantity > current.target.free_quantity) {
        quantityField.reject(`Itt legfeljebb ${pieces(current.target.free_quantity)} szabad.`);
        return;
    }
    current.quantity = quantity;
    isCounting = false;
    nextStep();
}

async function putAway(code) {
    clearSaid();
    const { target, quantity } = current;
    const text = `${pieces(quantity)} ${target.item_number}`;
    const from = source.barcode;
    let result;
    try {
        result = await book('/api/putaways', { source: from, item_code: current.code, quantity, target: code }, `${text}, ${from} → ${code}`);
    } catch (error) {
        await handleError(error);
        return;
    }
    await continueAt(from);
    say(`${result.prefix}${text} betárolva: ${code}.${source === null ? '' : ` A(z) ${from} helyen maradt még áru.`}`, { kind: 'success' });
}

/** A könyvelés már megtörtént: ha a hely friss tartalma nem érhető el, a dolgozó a hely beolvasásával folytatja. */
async function continueAt(barcode) {
    clearSource();
    try {
        const place = await readSource(barcode);
        source = place.stock.some((row) => row.free_quantity > 0) ? place : null;
    } catch {
        source = null;
    }
    nextStep();
}

/** Ami nem a célhely hibája, ahhoz a cikk friss adatai kellenek; a célhelyé a mezőnél marad, a többi adat változatlan. */
async function handleError(error) {
    if (error.code === 'WRONG_LOCATION') {
        current.target = { ...current.target, target: error.details.expected_location };
        showItem(false);
        throw error;
    }
    if (error.code !== 'INSUFFICIENT_STOCK' && !error.code?.startsWith('ITEM_')) {
        throw error;
    }
    try {
        current.target = await readTarget(current.code);
    } catch {
        throw error;
    }
    if (current.target.obstacle !== null) {
        nextStep();
        return;
    }
    if (error.code !== 'INSUFFICIENT_STOCK') {
        showItem(false);
        throw error;
    }
    current.quantity = current.target.free_quantity;
    isCounting = true;
    targetField.clear();
    nextStep();
    quantityField.reject(`${error.message} A friss szabad mennyiség: ${pieces(current.target.free_quantity)}.`);
}
