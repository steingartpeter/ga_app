import { confirmAction } from '../core/dialog.js';
import { el, localTime, pieces } from '../core/dom.js';
import { createScanner, ScanRejected } from './scan.js';
import { backLink, book, button, can, clearSaid, facts, read, recordId, say, sayError, startScreen } from './screen.js';
import { goal, itemLines, packageAction, problemAction, targetPicker } from './stock.js';

const PATH = `/api/transfers/${recordId}`;
const STATUSES = { PENDING: 'Felvételre vár', IN_PROGRESS: 'Folyamatban', COMPLETED: 'Elvégezve', CANCELLED: 'Lemondva' };
const canConfirm = can('transfer.confirm');
const canManage = can('transfer.manage');
const userId = Number(document.body.dataset.userId);

let task = null;
/** Az igazolás beolvasott lépései; a feladat bármely változása elölről kezdeti őket. */
let hasSource = false;
let itemCode = null;
let foundQuantity = null;
let isCounting = false;
/** A jogosult művelete a végrehajtás helyett: null, 'target' vagy 'cancel'. */
let managing = null;
let newTarget = null;
let cancelSource = null;

const { content, refresh } = startScreen({
    load: (get) => get(PATH),
    render(data) {
        const before = task === null ? null : version();
        task = data;
        if (before === version()) {
            render();
        } else {
            restart();
        }
    },
});
const scanner = createScanner(content);
const version = () => JSON.stringify([task.status, task.target, task.previous_target, task.executor_id]);
const isOpen = () => task.status === 'PENDING' || task.status === 'IN_PROGRESS';
const isStarted = () => task.status === 'IN_PROGRESS';
const isMine = () => isStarted() && task.executor_id === userId;
const subject = () => `${pieces(task.quantity)} ${task.item_number}, ${task.source} → ${task.target}`;

/* Felvétel */
const pickUpField = scanner.codeField({
    id: 'pick-up',
    label: 'Felvétel: olvassa be a forráshelyet',
    submitLabel: 'Felvétel',
    onScan: (code) => pickUp(code, false),
});

async function pickUp(code, isTakeOver) {
    clearSaid();
    try {
        const { prefix } = await book(`${PATH}/pick-up`, { source: code, ...(isTakeOver ? { take_over: true } : {}) }, subject());
        await refresh();
        say(`${prefix}A feladatot felvette. Vigye át az árut, majd igazolja.`, { kind: 'success' });
    } catch (error) {
        if (error.code !== 'TASK_TAKEN' || isTakeOver) {
            await rejectScan(error);
            return;
        }
        if (await confirmAction({
            title: 'Más megkezdett feladata',
            text: `Ezt a feladatot ${error.details.executor_name} kezdte meg. Átveszi?`,
            confirmLabel: 'Átveszem',
        })) {
            // Módosított tartalom, ezért új művelet, új azonosítóval.
            await pickUp(code, true);
        } else {
            await refresh();
            pickUpField.clear();
        }
    }
}

/** Friss adatok; ha a feladat közben megváltozott, a hiba már nem a beolvasott mezőé. */
async function rejectScan(error) {
    const before = version();
    await refresh();
    if (before === version()) {
        throw error;
    }
    if (error.code === 'TASK_TAKEN') {
        sayError(error, { text: `${task.executor_name ?? error.details.executor_name} közben átvette. Nem könyvelődött, a folytatáshoz vegye fel újra.` });
    } else if (error.code === 'WRONG_LOCATION') {
        // A hiba szövegében már az új hely áll, miközben a képernyő előbb a korábbit kérheti.
        sayError(error, { text: 'A feladat közben megváltozott, nem könyvelődött.' });
    } else {
        sayError(error);
    }
}

/* Lecserélt célhely */
const previousField = scanner.codeField({
    id: 'previous-target',
    label: 'Olvassa be a korábbi célhelyet, ha üres',
    submitLabel: 'A hely üres',
    async onScan(code) {
        clearSaid();
        const place = task.previous_target;
        try {
            const { prefix } = await book(`${PATH}/previous-target-empty`, { location: code }, `${place}, ${task.item_number}`);
            await refresh();
            say(`${prefix}Igazolva: a(z) ${place} hely üres. Az új célhely: ${task.target}.`, { kind: 'success' });
        } catch (error) {
            await rejectScan(error);
        }
    },
});

/* Igazolás: forráshely → cikk → kiürült → célhely */
const sourceField = scanner.codeField({
    id: 'source',
    label: 'Forráshely',
    onScan(code) {
        clearSaid();
        assertPlace(code, task.source);
        hasSource = true;
        nextStep();
    },
});
const itemField = scanner.codeField({
    id: 'item',
    label: 'Cikk',
    async onScan(code) {
        clearSaid();
        await read(`${PATH}/item?${new URLSearchParams({ code })}`);
        itemCode = code;
        nextStep();
    },
});
const empty = el('input', { type: 'checkbox', id: 'source-empty' });
const emptyCheck = el('label', { class: 'choice confirm-check', for: 'source-empty' }, empty, 'A forráshely kiürült');
empty.addEventListener('change', () => nextStep());
const quantityField = scanner.quantityField({ id: 'quantity', label: 'Megszámolt darabszám', min: 0, onEnter: () => takeQuantity() });
const quantityBar = el('div', { class: 'action-bar' }, button('Rendben', takeQuantity, 'button-main'));
const targetField = scanner.codeField({
    id: 'target',
    label: 'Célhely: a beolvasás igazol',
    submitLabel: 'Áthelyezés igazolása',
    onScan: (code) => confirm(code),
});
const differenceButton = button('Eltérő darabszám', () => {
    isCounting = true;
    nextStep();
});
const restartButton = button('Elölről', () => {
    clearSaid();
    restart();
});

function takeQuantity() {
    const quantity = quantityField.read();
    if (quantity !== null) {
        foundQuantity = quantity === task.quantity ? null : quantity;
        isCounting = false;
        nextStep();
    }
}

function assertPlace(code, expected) {
    if (code.trim() !== expected) {
        throw new ScanRejected(`Nem ez a várt tárhely. A várt hely: ${expected}.`);
    }
}

async function confirm(code) {
    clearSaid();
    const text = subject();
    const isDifferent = foundQuantity !== null;
    const body = {
        source: task.source, item_code: itemCode, target: code, source_empty: empty.checked,
        ...(isDifferent ? { found_quantity: foundQuantity } : {}),
    };
    try {
        const { prefix } = await book(`${PATH}/confirm`, body, isDifferent ? `${text}, megszámolva: ${pieces(foundQuantity)}` : text);
        await refresh();
        say(`${prefix}Áthelyezve: ${text}.${isDifferent ? ' Az eltérés miatt leltárkérés készült.' : ''}${remainderText()}`, { kind: 'success' });
    } catch (error) {
        if (error.code !== 'WRONG_ITEM') {
            await rejectScan(error);
            return;
        }
        const scanned = itemCode;
        itemCode = null;
        targetField.clear();
        nextStep();
        itemField.input.value = scanned;
        itemField.reject(error);
    }
}

/** A jelzésből indult áthelyezés után a kolliban maradt darabok következnek. */
const remainderText = () => (task.package_id === null ? '' : ` A maradék a ${task.package_number} kolliban vár, tárolja be ide: ${task.target}.`);

/* Célhely módosítása és lemondás */
const picker = targetPicker({
    scanner,
    label: 'Új célhely',
    onPick(barcode) {
        clearSaid();
        newTarget = barcode;
        nextStep();
    },
});
const targetSummary = el('div', { class: 'screen' });
const changeBar = el('div', { class: 'action-bar' }, button('Célhely módosítása', changeTarget, 'button-main'));
const cancelSourceField = scanner.codeField({
    id: 'cancel-source',
    label: 'Forráshely, ahová az árut visszatették',
    onScan(code) {
        assertPlace(code, task.source);
        cancelSource = code;
        nextStep();
    },
});
const cancelNote = el('div');
const cancelBar = el('div', { class: 'action-bar' }, button('Áthelyezés lemondása', cancel, 'button-main button-danger'));
const backButton = button('Vissza a feladathoz', () => {
    clearSaid();
    restart();
});
const changeButton = button('Célhely módosítása', () => manage('target'));
const cancelButton = button('Lemondás', () => manage('cancel'));
const manageNote = el('p', { class: 'message' });
const manageButtons = el('div', { class: 'field-pairs' }, changeButton, cancelButton);

function manage(action) {
    clearSaid();
    restart(action);
}

async function changeTarget() {
    clearSaid();
    const chosen = newTarget;
    try {
        await scanner.run(async () => {
            const { prefix } = await book(`${PATH}/change-target`, { target: chosen }, `${subject()}, új célhely: ${chosen}`);
            managing = null;
            await refresh();
            say(`${prefix}Az új célhely: ${chosen}.`, { kind: 'success' });
        });
    } catch (error) {
        const before = version();
        await refresh();
        if (before === version() && error.code?.startsWith('LOCATION_')) {
            newTarget = null;
            nextStep();
            picker.reject(chosen, error);
        } else {
            sayError(error);
        }
    }
}

async function cancel() {
    if (!await confirmAction({
        title: 'Áthelyezés lemondása',
        text: `${subject()}. ${task.no_fit_report_id === null ? '' : 'A „nem fér el” jelzés újra nyitott lesz. '}Lemondja az áthelyezést?`,
        confirmLabel: 'Lemondás',
        isDangerous: true,
    })) {
        return;
    }
    clearSaid();
    const body = isStarted() ? { source: cancelSource } : {};
    try {
        await scanner.run(async () => {
            const { prefix } = await book(`${PATH}/cancel`, body, subject());
            managing = null;
            await refresh();
            say(`${prefix}Az áthelyezés lemondva.${task.no_fit_report_id === null ? '' : ' A „nem fér el” jelzés újra nyitott.'}`, { kind: 'success' });
        });
    } catch (error) {
        sayError(error);
        await refresh();
    }
}

/* Megjelenítés */
const itemCard = el('div', { class: 'chosen' });
const headline = el('div');
const details = el('div');
const closedNote = el('div', { class: 'message next-step' });
content.append(
    backLink('/m/transfers', 'Áthelyezések'), headline, closedNote, itemCard,
    pickUpField.element, previousField.element, sourceField.element, itemField.element, emptyCheck, targetField.element,
    quantityField.element, quantityBar, differenceButton, restartButton,
    picker.element, targetSummary, changeBar, cancelNote, cancelSourceField.element, cancelBar, backButton,
    manageButtons, manageNote, details);

function restart(action = null) {
    hasSource = false;
    itemCode = null;
    foundQuantity = null;
    isCounting = false;
    empty.checked = false;
    managing = action;
    newTarget = null;
    cancelSource = null;
    [pickUpField, previousField, sourceField, itemField, quantityField, targetField, cancelSourceField]
        .forEach((field) => field.clear());
    nextStep();
}

function nextStep() {
    render();
    const isWorking = canConfirm && isOpen() && managing === null;
    const isMoving = isWorking && isMine();
    const isConfirming = isMoving && task.previous_target === null;
    const isLast = isConfirming && itemCode !== null && !isCounting;
    const isCancelling = managing === 'cancel';
    const needsSource = isCancelling && isStarted() && cancelSource === null;
    const steps = [
        [pickUpField, isWorking && !isMine()],
        [previousField, isMoving && task.previous_target !== null],
        [sourceField, isConfirming && !hasSource],
        [itemField, isConfirming && hasSource && itemCode === null],
        [quantityField, isCounting],
        [targetField, isLast && empty.checked],
        [picker, managing === 'target' && newTarget === null],
        [cancelSourceField, needsSource],
    ];
    steps.forEach(([field, isShown]) => { field.element.hidden = !isShown; });
    emptyCheck.hidden = !isLast;
    differenceButton.hidden = !isLast;
    restartButton.hidden = !isConfirming || !hasSource;
    quantityBar.hidden = !isCounting;
    targetSummary.hidden = newTarget === null;
    changeBar.hidden = newTarget === null;
    cancelNote.hidden = !isCancelling;
    cancelBar.hidden = !isCancelling || needsSource;
    backButton.hidden = managing === null;
    if (newTarget !== null) {
        targetSummary.replaceChildren(goal('Az új célhely:', newTarget), button('Másik hely', () => {
            newTarget = null;
            nextStep();
        }));
    }
    const field = steps.find(([, isShown]) => isShown)?.[0];
    if (field === undefined) {
        scanner.deactivate();
    } else {
        field.activate();
    }
}

function render() {
    itemCard.replaceChildren(...itemLines(task),
        el('p', { class: 'wide' }, foundQuantity === null ? pieces(task.quantity) : `Megszámolva ${pieces(foundQuantity)} a várt ${pieces(task.quantity)} helyett`));
    headline.hidden = !isOpen() || managing !== null;
    headline.replaceChildren(headlineBox());
    cancelNote.replaceChildren(el('p', { class: 'message message-warning' }, isStarted()
        ? `Előbb tegyék vissza az árut ide: ${task.source}. Ezután olvassa be a helyet.`
        : 'A feladatot még senki nem vette fel, az áru a helyén van.'));
    closedNote.hidden = isOpen();
    const opening = task.status === 'COMPLETED' && task.package_id !== null ? packageAction(task.package_id) : null;
    closedNote.replaceChildren(
        el('p', {}, `${STATUSES[task.status] ?? task.status}: ${subject()}.${task.status === 'COMPLETED' ? remainderText() : ''}`),
        ...(opening === null ? [] : [button(opening.label, opening.run, '')]),
        el('a', { class: opening === null ? 'button' : 'button button-secondary', href: '/m/transfers' }, 'Következő áthelyezés'));
    const isWaiting = task.previous_target !== null;
    manageButtons.hidden = !canManage || !isOpen() || managing !== null || isWaiting;
    manageNote.hidden = !isOpen() || managing !== null || !(canManage && isWaiting) && canConfirm;
    manageNote.textContent = isWaiting
        ? `A feladat addig nem módosítható és nem mondható le, amíg a dolgozó nem igazolja, hogy a(z) ${task.previous_target} hely üres.`
        : 'Az áthelyezést raktári dolgozó végzi el és igazolja.';
    const report = task.no_fit_report_id === null
        ? null : problemAction({ code: 'ITEM_HAS_NO_FIT_REPORT', details: { report_id: task.no_fit_report_id } });
    details.replaceChildren(facts([
        ['Állapot', STATUSES[task.status] ?? task.status],
        ['Felvette', task.executor_name],
        ['Korábbi célhely', task.previous_target],
        ['Indította', `${task.started_by}, ${localTime(task.created_at)}`],
    ]), ...(report === null ? [] : [button(report.label, report.run)]));
}

function headlineBox() {
    if (canConfirm && isMine() && task.previous_target !== null) {
        return goal('A célhely megváltozott. Előbb nézze meg, hogy üres-e:', task.previous_target);
    }
    if (hasSource && itemCode !== null) {
        return goal('Vigye ide:', task.target);
    }
    return goal(isStarted() && !isMine() ? `${task.executor_name} kezdte meg. Áthelyezés:` : 'Áthelyezés:', `${task.source} → ${task.target}`);
}
