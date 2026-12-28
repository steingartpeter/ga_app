import { confirmAction } from '../core/dialog.js';
import { el, leave, localTime, pieces } from '../core/dom.js';
import { createScanner } from './scan.js';
import {
    backLink, book, button, can, canAuthorize, clearSaid, isOpen, lineProgress, read, recordId, say, sayError, setTitle,
    startScreen, TELL_AUTHORIZED,
} from './screen.js';
import { goal, isPaused, problemAction, problemBox, problemText } from './stock.js';

const PATH = `/api/packages/${recordId}`;

let pack = null;
/** A beolvasott cikk és a kódja, majd az igazolt darabszám. */
let current = null;
let quantity = null;
/** Igaz: a dolgozó a „Nem fér el” jelzést adja le, nem betárol. */
let isReporting = false;

const { content, refresh } = startScreen({
    async load(get) {
        const [data, { receipts }] = await Promise.all([get(PATH), get(`${PATH}/receipts`)]);
        // A kész kolli a szállítmány következő kolliját vagy az átvétel befejezését kínálja fel.
        const next = data.status === 'DONE' && isOpen(data.notice_status)
            ? (await get(`/api/shipments/${data.shipment_id}`)).packages.filter(({ status }) => status === 'ARRIVED') : [];
        return { ...data, receipts, next };
    },
    render(data) {
        const wasBookable = pack !== null && canBook();
        pack = data;
        render();
        if (!wasBookable && canBook()) {
            clearItem();
            showEntry();
        }
    },
});
const scanner = createScanner(content);
const canBook = () => pack.status === 'ARRIVED' && isOpen(pack.notice_status);
const readItem = (code) => read(`${PATH}/item?${new URLSearchParams({ code })}`);

/* Cikk → darabszám és állapot → célhely; a célhely beolvasása könyvel */
const itemField = scanner.codeField({
    id: 'item',
    label: 'Cikk',
    async onScan(code) {
        clearSaid();
        const item = await readItem(code);
        // Közben más készre jelenthette a kollit, vagy befejezhette az átvételt.
        const closed = Object.values(item.targets).find(({ obstacle }) => /^(PACKAGE|NOTICE)_/.test(obstacle?.code ?? ''))?.obstacle;
        if (closed !== undefined) {
            itemField.clear();
            await refresh();
            say(closed.message, { kind: 'warning' });
            return;
        }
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
const quantityField = scanner.quantityField({ id: 'quantity', label: 'Megszámolt darabszám', onEnter: () => takeQuantity() });
const reportField = scanner.quantityField({ id: 'report-quantity', label: 'Hány darab marad a kolliban?' });
const targetField = scanner.codeField({
    id: 'target',
    label: 'Célhely: a beolvasás könyvel',
    submitLabel: 'Betárolás',
    onScan(code) {
        return putAway({ item_code: current.code, location: code, quantity, status: status(), surplus_confirmed: false }, current.item);
    },
});
const itemCard = el('div', { class: 'chosen chosen-item' });
const task = el('div');
const intact = el('input', { type: 'radio', name: 'status', id: 'status-available', value: 'AVAILABLE' });
const damaged = el('input', { type: 'radio', name: 'status', id: 'status-damaged', value: 'DAMAGED' });
intact.checked = true;
const segments = el('div', { class: 'segments' },
    el('label', { class: 'choice', for: intact.id }, intact, 'Ép'),
    el('label', { class: 'choice', for: damaged.id }, damaged, 'Sérült'));
const statusField = el('fieldset', { class: 'field' }, el('legend', { class: 'visually-hidden' }, 'Állapot'), segments);
[intact, damaged].forEach((input) => input.addEventListener('change', () => {
    clearSaid();
    nextStep();
}));
const quantityBar = el('div', { class: 'action-bar' }, button('Tovább', () => takeQuantity(), 'button-main'));
const noFitButton = button('Nem fér el', () => {
    clearSaid();
    isReporting = true;
    nextStep();
});
const recountButton = button('Darabszám', () => {
    clearSaid();
    quantity = null;
    targetField.clear();
    nextStep();
});
const reportNote = el('p', { class: 'message message-warning' },
    'Ami elfér, azt előbb tárolja be. A többit hagyja a kolliban: a cikk mozgása szünetel, amíg a trouble shooter nagyobb helyet nem ad.');
const reportBack = button('Mégsem jelzem', () => {
    clearSaid();
    isReporting = false;
    reportField.clear();
    nextStep();
});
const reportBar = el('div', { class: 'action-bar' }, button('Jelzés rögzítése', report, 'button-main'));
const doneButton = button('Kolli kész', openReview, 'button-main');
const entry = el('div', { class: 'screen' }, itemField.element, doneButton, itemCard, task, quantityField.element, statusField,
    targetField.element, quantityBar, reportField.element, reportNote, reportBack, reportBar);

const status = () => (damaged.checked ? damaged.value : intact.value);
const target = () => current.item.targets[status()];

/** Mindig az első hiányzó lépés látszik; ami már megvan, az összefoglalva marad fölötte. */
function nextStep() {
    renderSteps();
    if (current === null) {
        itemField.activate();
    } else if (isReporting) {
        reportField.activate();
    } else if (target().obstacle !== null) {
        scanner.deactivate();
    } else if (quantity === null) {
        quantityField.activate();
    } else {
        targetField.activate();
    }
}

function renderSteps() {
    const isStopped = current !== null && !isReporting && target().obstacle !== null;
    const isCounting = current !== null && !isReporting && !isStopped && quantity === null;
    const isLast = current !== null && !isReporting && !isStopped && quantity !== null;
    itemField.element.hidden = current !== null;
    doneButton.hidden = current !== null;
    itemCard.hidden = current === null;
    task.hidden = current === null || isReporting;
    quantityField.element.hidden = !isCounting;
    // A sérült darab a szünetelő cikkből is betárolható, ezért az állapot akadálynál is választható.
    statusField.hidden = !(isCounting || isStopped);
    quantityBar.hidden = !isCounting;
    targetField.element.hidden = !isLast;
    noFitButton.hidden = current === null || isReporting || damaged.checked || !current.item.can_report_no_fit || !can('putaway.report');
    [reportField.element, reportNote, reportBack, reportBar].forEach((element) => { element.hidden = !isReporting; });
    // Mindig a látható részen: számolás közben az állapot mellett, a célhelynél a mező gombjai után.
    (isLast ? targetField.element : segments).append(...(isLast ? [recountButton] : []), noFitButton);
    overview.forEach((element) => { element.hidden = current !== null; });
    if (current !== null) {
        showItem();
        task.replaceChildren(isStopped ? problemBox(target().obstacle) : targetGoal());
    }
}

function showItem() {
    const { item } = current;
    itemCard.replaceChildren(
        el('p', { class: 'wide' }, el('strong', {}, item.item_number), item.item_name),
        el('p', {}, `Várt: ${pieces(item.expected_quantity)}, betárolva: ${pieces(item.received_quantity)}`,
            ...(quantity === null || isReporting ? [] : [el('strong', {}, `Most: ${pieces(quantity)}${damaged.checked ? ', sérült' : ''}`)])),
        button('Másik cikk', () => {
            clearSaid();
            clearItem();
            nextStep();
        }));
}

function targetGoal() {
    const { target_type: type, target: place, locations } = target();
    if (type === 'STORAGE') {
        return goal(isRemainder(listed(current.item)) ? 'A maradék betárolható:' : 'Vigye ide:', place);
    }
    let text = 'Új cikk:';
    if (type === 'BLOCKED') {
        text = current.item.on_hold ? 'Az áru visszatartott:' : 'Sérült áru:';
    }
    const box = goal(text, type === 'BLOCKED' ? 'vigye zárolt helyre' : 'vigye bármelyik új cikk helyre');
    box.append(el('p', {}, locations.length === 0
        ? 'Most nincs használható hely. Szóljon a raktárvezetőnek.' : `Használható: ${locations.join(', ')}`));
    return box;
}

/** A cikk a kolli adatlapján; ott látszik a jelzése. */
const listed = (item) => pack.items.find(({ item_id: id }) => id === item.item_id);
/** Rendezett jelzés: a cikk nagyobb helyet kapott, és a kolliban maradt darabjai már betárolhatók. */
const isRemainder = (item) => item?.no_fit_report?.status === 'RESOLVED' && item.obstacle === null
    && item.standard_location !== null && item.received_quantity < item.expected_quantity;

/** A „Sérült” választás sem maradhat meg a következő cikkre. */
function clearItem() {
    current = null;
    quantity = null;
    isReporting = false;
    intact.checked = true;
    [itemField, quantityField, reportField, targetField].forEach((field) => field.clear());
}

function takeQuantity() {
    const counted = quantityField.read();
    if (counted !== null) {
        quantity = counted;
        nextStep();
    }
}

/** A kérés adatai a beolvasástól változatlanok: a többlet megerősítése pontosan azt könyveli, amit a dolgozó látott. */
async function putAway(receipt, item) {
    clearSaid();
    const code = receipt.location;
    const text = `${pieces(receipt.quantity)} ${item.item_number}`;
    const aside = { DAMAGED: ', sérült', ON_HOLD: ', visszatartott' };
    try {
        const { data, prefix } = await book(`${PATH}/receipts`, receipt,
            `${text}${aside[receipt.status] ?? ''}, ${code}, kolli: ${pack.package_number}`);
        clearItem();
        await refresh();
        if (canBook()) {
            nextStep();
        }
        const state = data?.stock_status ?? (item.on_hold && receipt.status === 'AVAILABLE' ? 'ON_HOLD' : receipt.status);
        say(`${prefix}${text}${aside[state] ?? ''} betárolva: ${code}.`, { kind: 'success' });
    } catch (error) {
        await handleReceiptError(error, receipt, item);
    }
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
            await putAway({ ...receipt, surplus_confirmed: true }, item);
            return;
        }
        quantity = null;
        targetField.clear();
        nextStep();
        await refresh();
        return;
    }
    await refresh();
    if (!canBook()) {
        sayError(error);
        return;
    }
    if (error.code === 'ITEM_NOT_ON_NOTICE' || error.code === 'ITEM_AMBIGUOUS') {
        clearItem();
        nextStep();
        itemField.input.value = receipt.item_code;
        itemField.reject(error);
        return;
    }
    if (current === null) {
        // A kolli közben lezárult, majd újra megnyílt: a lépések elölről indulnak.
        sayError(error);
        return;
    }
    if (isPaused(error) || error.code === 'WRONG_LOCATION') {
        await updateItem(error);
        if (target().obstacle !== null) {
            targetField.clear();
            nextStep();
            sayError(error, { text: problemText(error) });
            return;
        }
    }
    renderSteps();
    throw error;
}

/** A cikk célja időközben megváltozott; a darabszám és az állapot megmarad. */
async function updateItem(error) {
    try {
        current.item = await readItem(current.code);
    } catch {
        const place = error.details?.expected_location;
        const targets = { ...current.item.targets };
        targets[status()] = isPaused(error)
            ? { ...target(), obstacle: error } : { ...target(), target_type: 'STORAGE', target: place ?? target().target };
        current.item = { ...current.item, targets };
    }
}

async function report() {
    const left = reportField.read();
    if (left === null) {
        return;
    }
    clearSaid();
    const { code } = current;
    const text = `${pieces(left)} ${current.item.item_number}`;
    try {
        await scanner.run(async () => {
            // Más is könyvelhetett közben: a különbség friss mennyiségből készüljön.
            const item = await readItem(code);
            if (!await confirmMissing(item, left)) {
                current = { code, item };
                isReporting = false;
                reportField.clear();
                nextStep();
                return;
            }
            const { prefix } = await book('/api/no-fit-reports', { package_id: pack.id, item_code: code, quantity: left },
                `${text}, kolli: ${pack.package_number}`);
            clearItem();
            await refresh();
            if (canBook()) {
                nextStep();
            }
            say(`${prefix}Jelzés rögzítve: ${text} a kolliban marad. A többi cikk folytatható.`, { kind: 'success' });
        });
    } catch (error) {
        await refresh();
        if (canBook() && current !== null && isPaused(error)) {
            await updateItem(error);
            isReporting = false;
            nextStep();
        }
        sayError(error, isPaused(error) ? { text: problemText(error) } : {});
    }
}

/**
 * A jelzés után a cikk szünetel, ezért a már polcra tett, de nem könyvelt darab könyvelés nélkül maradna. Többletnél és
 * nem avizált cikknél nincs mihez mérni a hiányt.
 */
async function confirmMissing({ item_number: number, expected_quantity: expected, received_quantity: received }, left) {
    const missing = expected - received - left;
    return missing <= 0 || confirmAction({
        title: `${number}: hiányzó darabok`,
        text: `${pieces(missing)} sem betárolva, sem a kolliban nincs. Ha a polcra tette, előbb könyvelje.`,
        cancelLabel: 'Vissza a betároláshoz',
        confirmLabel: 'Hiányzik, jelzem',
    });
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
            current = { code, item: await readItem(code) };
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
            clearItem();
            showEntry();
            say(`${prefix}Jelzés rögzítve. Az árut elkülönítve tegye le.`, { kind: 'success' });
        });
    } catch (error) {
        sayError(error);
        await refresh();
    }
}

/* Kolli kész: előbb az eltérések, utána a megerősítés */
const reviewTitle = el('h2', { tabindex: '-1' }, 'Kolli kész?');
const reviewNote = el('div', { class: 'screen' });
const reviewItems = el('ul', { class: 'entries' });
const reviewButton = button('', finishPackage, 'button-main');
const reviewBar = el('div', { class: 'action-bar' }, reviewButton);
const review = el('section', { class: 'screen', hidden: true },
    reviewTitle, reviewNote,
    button('Vissza a kipakoláshoz', () => {
        clearSaid();
        showEntry();
    }),
    reviewItems, reviewBar);

const isDifferent = (item) => item.received_quantity !== item.expected_quantity || item.damaged_quantity > 0 || item.on_hold_quantity > 0
    || item.origin === 'UNADVISED';

async function openReview() {
    clearSaid();
    // Más is könyvelhetett közben: az összegzés friss adatokból készüljön.
    const isFresh = await scanner.run(refresh);
    if (!isFresh || !canBook()) {
        return;
    }
    renderReview();
    main.hidden = true;
    unknown.hidden = true;
    review.hidden = false;
    scanner.deactivate();
    scrollTo(0, 0);
    // Nem a gombra: egyező kollinál egy magában álló Enter megerősítés nélkül zárná le.
    reviewTitle.focus({ preventScroll: true });
}

function renderReview() {
    const waiting = pack.items.filter(({ no_fit_report: open }) => open?.status === 'OPEN'
        || ['PENDING', 'IN_PROGRESS'].includes(open?.transfer_status));
    const different = pack.items.filter(isDifferent);
    const hasDifference = different.length > 0 || pack.items.length === 0;
    reviewNote.replaceChildren(...(pack.has_open_no_fit
        ? [el('p', { class: 'message message-warning' }, 'A kolli még nem zárható le.'), ...waiting.map(waitingBox)]
        : [el('p', { class: `message ${hasDifference ? 'message-warning' : 'message-success'}` }, reviewText(different.length))]));
    reviewItems.replaceChildren(...[...different, ...pack.items.filter((item) => !isDifferent(item))].map((item) => el('li', {},
        el('strong', {}, item.item_number), el('span', {}, quantities(item)),
        ...(isDifferent(item) ? [el('span', { class: 'difference' }, differenceText(item))] : []))));
    reviewButton.textContent = hasDifference ? 'Kolli kész, eltéréssel' : 'Kolli kész';
    reviewBar.hidden = pack.has_open_no_fit;
}

function reviewText(count) {
    if (pack.items.length === 0) {
        return 'A kollinak nincs felvett tétele.';
    }
    return count === 0 ? 'Minden várt darab betárolva.' : `${count} cikk eltér az okmánytól. Nézze meg, nem maradt-e áru a kolliban.`;
}

function waitingBox(item) {
    const { id, transfer_id: transferId } = item.no_fit_report;
    const action = transferId === null
        ? problemAction({ code: 'ITEM_HAS_NO_FIT_REPORT', details: { report_id: id } })
        : problemAction({ code: 'ITEM_IN_TRANSFER', details: { task_id: transferId } });
    return el('div', { class: 'message' },
        el('p', {}, `${item.item_number}: ${transferId === null ? 'a „nem fér el” jelzés rendezésre vár' : 'az áthelyezés még nem készült el'}.`),
        ...(action === null ? [] : [button(action.label, action.run)]));
}

function differenceText(item) {
    const gap = item.received_quantity - item.expected_quantity;
    return [
        ...(gap === 0 ? [] : [`${gap < 0 ? 'Hiány' : 'Többlet'}: ${pieces(Math.abs(gap))}`]),
        ...(item.damaged_quantity > 0 ? ['van sérült darab'] : []),
        ...(item.on_hold_quantity > 0 ? ['van visszatartott darab'] : []),
        ...(item.origin === 'UNADVISED' ? ['nem avizált'] : []),
    ].join(', ');
}

async function finishPackage() {
    const different = pack.items.filter(isDifferent);
    const list = different.slice(0, 3).map((item) => `${item.item_number}: ${differenceText(item)}`).join('; ');
    const rest = different.length > 3 ? ` és még ${different.length - 3} cikk` : '';
    if ((different.length > 0 || pack.items.length === 0) && !await confirmAction({
        title: 'Kolli kész, eltéréssel',
        text: `A ${pack.package_number} kolli eltér az okmánytól. ${list}${rest}${list === '' ? '' : '. '}Valóban üres a kolli?`,
        confirmLabel: 'Kolli kész',
    })) {
        return;
    }
    await changeStatus('done', `A ${pack.package_number} kolli kész.`);
}

async function reopen() {
    if (!await confirmAction({
        title: 'Kipakolás folytatása',
        text: `A ${pack.package_number} kolli újra kipakolásra vár. Folytatja?`,
        confirmLabel: 'Kipakolás folytatása',
    })) {
        return;
    }
    await changeStatus('reopen', `A ${pack.package_number} kolli újra megnyitva.`);
}

async function changeStatus(action, text) {
    clearSaid();
    try {
        await scanner.run(async () => {
            const { prefix } = await book(`${PATH}/${action}`, {}, `${pack.package_number} (${pack.shipment_number})`);
            await refresh();
            say(`${prefix}${text}`, { kind: 'success' });
        });
    } catch (error) {
        await refresh();
        if (!review.hidden && canBook()) {
            renderReview();
        }
        sayError(error);
    }
}

/* Adatok */
const nav = el('nav', { class: 'step-links', 'aria-label': 'Továbblépés' });
const summary = el('p');
const closedNote = el('div', { class: 'message next-step' });
const unknownButton = button('Ismeretlen áru jelzése', () => showUnknown(''));
const items = el('ul', { class: 'entries' });
const receipts = el('ul', { class: 'entries' });
const receiptsTitle = el('summary', {});
const itemsTitle = el('h2', {}, 'Tételek');
const history = el('details', {}, receiptsTitle, receipts);
/** Beolvasott cikknél csak annak a teendője látszik. */
const overview = [nav, summary, unknownButton, itemsTitle, items, history];
const main = el('section', { class: 'screen' }, nav, summary, closedNote, entry, unknownButton, itemsTitle, items, history);
content.append(main, review, unknown);

/** Vissza a szkenneléshez a kolli többi nézetéből. */
function showEntry() {
    unknown.hidden = true;
    review.hidden = true;
    main.hidden = false;
    if (canBook()) {
        nextStep();
    }
}

function render() {
    setTitle(`Kolli: ${pack.package_number}`);
    nav.replaceChildren(backLink('/m/unpack', 'Kipakolás'),
        el('a', { class: 'touch-link', href: `/m/shipments/${pack.shipment_id}` }, `Szállítmány: ${pack.shipment_number} ›`));
    summary.textContent = `${pack.owner_name}, ${lineProgress(pack)}`;
    entry.hidden = !canBook();
    unknownButton.hidden = !canBook() || current !== null;
    closedNote.hidden = canBook();
    if (!canBook()) {
        closedNote.replaceChildren(...closedContent());
        clearItem();
        renderSteps();
        unknownButton.hidden = true;
        scanner.deactivate();
        showEntry();
    } else if (current !== null) {
        const fresh = listed(current.item);
        // A cél a beolvasáskori: a könyvelés úgyis újra ellenőrzi, a kiírt hely pedig nem változhat a dolgozó kezében.
        current.item = { ...current.item, expected_quantity: fresh?.expected_quantity ?? current.item.expected_quantity, received_quantity: fresh?.received_quantity ?? current.item.received_quantity };
        renderSteps();
    }
    items.replaceChildren(...pack.items.map(itemRow));
    if (pack.items.length === 0) {
        items.append(el('li', {}, 'A kollinak nincs felvett tétele.'));
    }
    receiptsTitle.textContent = `Könyvelések (${pack.receipts.length})`;
    receipts.replaceChildren(...pack.receipts.map(receiptRow));
}

function closedContent() {
    if (!isOpen(pack.notice_status)) {
        return [el('p', {}, 'A szállítmány átvétele már befejeződött, új könyvelés nem rögzíthető.')];
    }
    if (pack.status === 'EXPECTED') {
        return [el('p', {}, 'Ezt a kollit még nem vették át. Előbb olvassa be a szállítmány képernyőjén.')];
    }
    const [next] = pack.next;
    return [
        el('p', {}, `A kolli kész${pack.done_by === null ? '' : `: ${pack.done_by}, ${localTime(pack.done_at)}`}.`),
        next === undefined
            ? el('a', { class: 'button', href: `/m/shipments/${pack.shipment_id}/finish` }, 'Átvétel befejezése')
            : button(`Következő kolli: ${next.package_number}`, () => leave(`/m/packages/${next.id}`), ''),
        el('a', { class: 'button button-secondary', href: '/m/unpack' }, 'Másik kolli'),
        button('Kipakolás folytatása', reopen),
    ];
}

const quantities = (item) => `Várt: ${pieces(item.expected_quantity)}, betárolva: ${pieces(item.received_quantity)}${
    item.damaged_quantity > 0 ? `, sérült: ${pieces(item.damaged_quantity)}` : ''}${
    item.on_hold_quantity > 0 ? `, visszatartott: ${pieces(item.on_hold_quantity)}` : ''}`;

function itemRow(item) {
    return el('li', {},
        el('strong', {}, item.item_number), el('span', {}, item.item_name), el('span', {}, quantities(item)),
        ...(item.origin === 'UNADVISED' ? [el('span', {}, 'Nem avizált tétel')] : []),
        ...(item.obstacle === null ? [] : [el('span', { class: 'difference' }, problemText(item.obstacle))]),
        ...(isRemainder(item) ? [el('span', { class: 'difference' }, `A maradék betárolható: ${item.standard_location}`)] : []));
}

function receiptRow(receipt) {
    const states = { DAMAGED: ', sérült', ON_HOLD: ', visszatartott' };
    return el('li', {},
        el('strong', {}, `${pieces(receipt.quantity)} ${receipt.item_number}`),
        el('span', {}, `${receipt.location}${states[receipt.stock_status] ?? ''}`),
        el('span', {}, `${receipt.received_by}, ${localTime(receipt.received_at)}`),
        ...(receipt.corrected_at === null ? [] : [el('span', {}, `Javítva: ${localTime(receipt.corrected_at)}. ${receipt.correction_reason ?? ''}`)]));
}
