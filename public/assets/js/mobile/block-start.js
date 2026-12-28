import { el, leave, pieces } from '../core/dom.js';
import { createScanner, ScanRejected, signalError } from './scan.js';
import { backLink, book, button, clearSaid, read, say, sayError, setTitle, startScreen } from './screen.js';
import { blockName, goal, itemLines, problemBox, problemText, stockStatus } from './stock.js';

const TITLE = 'Zárolás vagy feloldás';
const TYPES = { STORAGE: 'BLOCK', NEW_PART: 'BLOCK', BLOCKED: 'UNBLOCK' };

/** A beolvasott hely; a típusa dönti el, hogy zárolás vagy feloldás indul. */
let source = null;
/** A beolvasott cikk kódja és az indítás adatai. */
let current = null;
/** Zárolásnál az új állapot, vegyes zárolt helynél a feloldandó; amíg nem választották ki, null. */
let picked = null;
/** Igaz: a feloldandó állapotú áru közben elfogyott; a maradékot akkor is ki kell választani, ha már csak egyféle. */
let mustPick = false;
let quantity = null;
let target = null;

const { content } = startScreen({ render: () => nextStep() });
const scanner = createScanner(content);
const isUnblock = () => source.type === 'UNBLOCK';
const readItem = (code) => read(`/api/blocks/target?${new URLSearchParams({ source: source.barcode, code })}`);

const sourceField = scanner.codeField({
    id: 'source',
    label: 'Az áru mostani helye',
    async onScan(code) {
        clearSaid();
        const place = await read(`/api/stock/location?${new URLSearchParams({ barcode: code })}`);
        if (TYPES[place.type] === undefined) {
            throw new ScanRejected(`A(z) ${place.barcode} helyről nem indítható zárolás vagy feloldás.`);
        }
        if (place.stock.length === 0) {
            throw new ScanRejected(`A(z) ${place.barcode} helyen nincs áru.`);
        }
        source = { barcode: place.barcode, type: TYPES[place.type] };
        nextStep();
    },
});
const itemField = scanner.codeField({
    id: 'item',
    label: 'Cikk',
    async onScan(code) {
        clearSaid();
        const data = await readItem(code);
        if (data.stock.length === 0) {
            throw new ScanRejected(`A(z) ${source.barcode} helyen nem a(z) ${data.item_number} cikk áll.`);
        }
        current = { code, data };
        nextStep();
    },
});
const quantityField = scanner.quantityField({ id: 'quantity', label: 'Darabszám', onEnter: () => takeQuantity() });
const statusField = el('fieldset', { class: 'field' });
const statusError = el('p', { class: 'field-error', id: 'status-error', role: 'alert' });
const quantityBar = el('div', { class: 'action-bar' }, button('Tovább', () => takeQuantity(), 'button-main'));
const targetField = scanner.codeField({
    id: 'target',
    label: 'Célhely',
    onScan(code) {
        pickTarget(code.trim());
    },
});
const places = el('ul', { class: 'free-list' });
const placesNote = el('p');
const back = backLink('/m/blocks', 'Nyitott feladatok');
const headline = el('div');
const itemCard = el('div', { class: 'chosen chosen-item' });
const problem = el('div');
const discontinued = el('p', { class: 'message message-warning' }, 'A cikk kivezetett: a zárolt darabok később nem oldhatók fel.');
const summary = el('div', { class: 'screen' });
const restart = button('Másik hely', () => {
    clearSaid();
    source = null;
    sourceField.clear();
    clearItem();
    nextStep();
});
const startBar = el('div', { class: 'action-bar' }, button('', start, 'button-main'));
content.append(
    back, headline, sourceField.element, itemField.element, itemCard, problem, discontinued,
    quantityField.element, statusField, quantityBar, targetField.element, placesNote, places, summary, startBar, restart);

/** Szabad darabot tartalmazó, megfelelő állapotú készletsor; vegyes helynél a választásig undefined. */
function row() {
    const { stock } = current.data;
    if (!isUnblock()) {
        return stock.find(({ free_quantity: free }) => free > 0) ?? stock[0];
    }
    return stock.length === 1 && !mustPick ? stock[0] : stock.find(({ stock_status: status }) => status === picked);
}
const needsStatus = () => !isUnblock() || mustPick || current.data.stock.length > 1;
/** A cél a rendszeré, ha a cikknek van standard helye; egyébként a dolgozó választ. */
const isTargetFixed = () => isUnblock() && current.data.target !== null;

/** Mindig az első hiányzó lépés látszik; ami már megvan, összefoglalva marad fölötte. */
function nextStep() {
    const isStopped = current !== null && current.data.obstacle !== null;
    const isCounting = current !== null && !isStopped && quantity === null;
    const isReady = current !== null && !isStopped && quantity !== null && (isTargetFixed() || target !== null);
    const isPlacing = quantity !== null && !isStopped && !isReady;
    sourceField.element.hidden = source !== null;
    itemField.element.hidden = source === null || current !== null;
    itemCard.hidden = current === null;
    problem.hidden = !isStopped;
    discontinued.hidden = current === null || isStopped || isUnblock() || current.data.item_status !== 'DISCONTINUED';
    [quantityField.element, quantityBar].forEach((element) => { element.hidden = !isCounting; });
    statusField.hidden = !isCounting || !needsStatus();
    [targetField.element, placesNote, places].forEach((element) => { element.hidden = !isPlacing; });
    [summary, startBar].forEach((element) => { element.hidden = !isReady; });
    restart.hidden = source === null || current !== null;
    // A cikk után a művelet a címben áll, hogy a kötelező választás és a fő gomb is görgetés nélkül látszódjon.
    back.hidden = source !== null;
    headline.hidden = source === null || current !== null;
    setTitle(source === null ? TITLE : blockName(source.type));
    if (source !== null) {
        headline.replaceChildren(goal(`${source.barcode} helyről:`, blockName(source.type)));
    }
    if (current !== null) {
        showItem(isStopped);
    }
    if (isCounting) {
        showStatuses();
        quantityField.activate();
    } else if (isPlacing) {
        showPlaces();
        targetField.activate();
    } else if (isReady) {
        scanner.deactivate();
        showSummary();
    } else if (isStopped) {
        scanner.deactivate();
        const { obstacle } = current.data;
        problem.replaceChildren(problemBox(obstacle, obstacle.code === 'INSUFFICIENT_STOCK'
            ? 'Nincs szabad darab: ami itt áll, az foglalt.' : problemText(obstacle)));
    } else {
        (source === null ? sourceField : itemField).activate();
    }
}

function showItem(isStopped) {
    const { data } = current;
    const free = data.stock.map((each) => `${isUnblock() ? `${stockStatus(each.stock_status).toLowerCase()}, ` : ''}szabad: ${pieces(each.free_quantity)}`);
    itemCard.replaceChildren(...itemLines(data),
        el('p', {}, `${source.barcode}, ${free.join('; ')}`),
        isStopped || quantity === null
            ? button('Másik cikk', () => {
                clearSaid();
                clearItem();
                nextStep();
            })
            : button('Darabszám', () => {
                clearSaid();
                recount();
            }));
}

/** Alapérték nincs: a dolgozónak kell eldöntenie. */
function showStatuses() {
    const options = isUnblock()
        ? current.data.stock.map(({ stock_status: status, free_quantity: free }) => ({ status, isDisabled: free === 0 }))
        : ['DAMAGED', 'ON_HOLD'].map((status) => ({ status, isDisabled: false }));
    statusError.textContent = '';
    statusField.replaceChildren(
        el('legend', {}, isUnblock() ? 'Melyiket oldja fel?' : 'Miért zárolja?'),
        el('div', { class: 'segments segments-wide' }, ...options.map(({ status, isDisabled }) => {
            const input = el('input', {
                type: 'radio', name: 'status', id: `status-${status.toLowerCase()}`, value: status, disabled: isDisabled, 'aria-describedby': 'status-error',
            });
            input.checked = status === picked;
            input.addEventListener('change', () => {
                picked = status;
                statusError.textContent = '';
                quantityField.activate();
            });
            return el('label', { class: 'choice', for: input.id }, input, stockStatus(status));
        })),
        statusError);
}

function takeQuantity() {
    const counted = quantityField.read();
    if (counted === null) {
        return;
    }
    if (needsStatus() && picked === null) {
        statusError.textContent = 'Válasszon: sérült vagy visszatartott.';
        signalError();
        statusField.querySelector('input:not(:disabled)').focus();
        return;
    }
    const { free_quantity: free } = row();
    if (counted > free) {
        quantityField.reject(`Legfeljebb ${pieces(free)} szabad.`);
        return;
    }
    clearSaid();
    quantity = counted;
    nextStep();
}

function recount() {
    quantity = null;
    target = null;
    targetField.clear();
    nextStep();
}

function showPlaces() {
    const { locations } = current.data;
    const kind = isUnblock() ? 'új cikk hely' : 'zárolt hely';
    placesNote.textContent = locations.length === 0 ? `Most nincs használható ${kind}. Szóljon a raktárvezetőnek.` : `Használható ${kind}:`;
    places.replaceChildren(...locations.map((barcode) => el('li', {}, button(barcode, () => pickTarget(barcode)))));
}

function pickTarget(barcode) {
    clearSaid();
    target = barcode;
    nextStep();
}

const place = () => (isTargetFixed() ? current.data.target : target);

function showSummary() {
    const status = isUnblock() ? row().stock_status : picked;
    const box = goal(`${blockName(source.type)}: ${pieces(quantity)}, ${stockStatus(status).toLowerCase()}`, `${source.barcode} → ${place()}`);
    summary.replaceChildren(
        box,
        el('p', { class: 'hint' }, 'A készlet csak a célhely beolvasásakor változik, addig a darabok foglaltak.'),
        ...(isTargetFixed() ? [] : [button('Másik célhely', () => {
            clearSaid();
            target = null;
            targetField.clear();
            nextStep();
        })]));
    startBar.querySelector('button').textContent = `${blockName(source.type)} indítása`;
    // Nem a gombra: a darabszám megismételt Entere ne indítson feladatot.
    box.tabIndex = -1;
    box.focus({ preventScroll: true });
    scrollTo(0, 0);
}

function clearItem() {
    current = null;
    picked = null;
    mustPick = false;
    quantity = null;
    target = null;
    [itemField, quantityField, targetField].forEach((field) => field.clear());
}

async function start() {
    clearSaid();
    const isFixed = isTargetFixed();
    const chosen = place();
    const body = {
        source: source.barcode, item_code: current.code, source_status: row().stock_status, quantity,
        ...(isFixed ? {} : { target: chosen }), ...(isUnblock() ? {} : { target_status: picked }),
    };
    try {
        await scanner.run(async () => {
            const { data, prefix } = await book(isUnblock() ? '/api/unblocks' : '/api/blocks', body,
                `${pieces(quantity)} ${current.data.item_number}, ${source.barcode} → ${chosen}`);
            if (data !== null) {
                await leave(`/m/blocks/${data.task_id}`);
            }
            // A lemondáskor derült ki, hogy a feladat már elindult; az azonosítója nem ismert.
            source = null;
            sourceField.clear();
            clearItem();
            nextStep();
            say(`${prefix}A feladat a nyitottak között van.`, { kind: 'success', action: { label: 'Nyitott feladatok', run: () => leave('/m/blocks') } });
        });
    } catch (error) {
        await handleStartError(error, body, chosen);
    }
}

async function handleStartError(error, { source_status: sent }, chosen) {
    if (!await reloadItem()) {
        nextStep();
        sayError(error);
        return;
    }
    const { obstacle, stock } = current.data;
    const left = stock.find(({ stock_status: status }) => status === sent)?.free_quantity ?? 0;
    if (obstacle !== null) {
        nextStep();
        // Az akadály oka már a képernyőn áll; más hibánál a saját szövege mondja meg a teendőt.
        sayError(error, error.code === obstacle.code ? { text: 'A feladat nem indult el.' } : {});
    } else if (left === 0) {
        // A maradék más állapotú: a megkezdett darabszámmal nem indulhat el.
        picked = null;
        mustPick = true;
        quantityField.clear();
        recount();
        sayError(error, { text: 'A kiválasztott állapotú áru elfogyott. Válasszon újra.' });
    } else if (error.code === 'INSUFFICIENT_STOCK') {
        recount();
        quantityField.reject(error.message);
    } else if (error.code?.startsWith('LOCATION_') && !isTargetFixed()) {
        target = null;
        nextStep();
        targetField.input.value = chosen;
        targetField.reject(error);
    } else {
        nextStep();
        sayError(error);
    }
}

/**
 * Friss adatok a sikertelen indítás után. Ha az áru már nincs a helyen, a hely vagy a cikk beolvasása következik.
 * @returns {Promise<boolean>} hamis: a cikk már nem indítható innen, a lépések törölve
 */
async function reloadItem() {
    let failure = null;
    await scanner.run(async () => {
        try {
            current.data = await readItem(current.code);
        } catch (caught) {
            failure = caught.code ?? '';
        }
    });
    if (failure === 'INSUFFICIENT_STOCK' || failure?.startsWith('LOCATION_')) {
        source = null;
        sourceField.clear();
    } else if (failure?.startsWith('ITEM_') !== true && (failure !== null || current.data.stock.length > 0)) {
        // Hálózati hibánál a korábbi adatok maradnak: a könyvelés hibája a fontos.
        return true;
    }
    clearItem();
    return false;
}
