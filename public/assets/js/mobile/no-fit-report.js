import { confirmAction } from '../core/dialog.js';
import { el, leave, localTime, pieces } from '../core/dom.js';
import { createScanner } from './scan.js';
import { backLink, book, button, can, clearSaid, facts, recordId, say, sayError, startScreen } from './screen.js';
import { dimensionsText, goal, itemLines, packageAction, problemAction, problemBox, targetPicker } from './stock.js';

const PATH = `/api/no-fit-reports/${recordId}`;
const STATUSES = { OPEN: 'Nyitott', RESOLVED: 'Rendezve', CANCELLED: 'Visszavonva' };
const canResolve = can('putaway.resolve') && can('transfer.start');

let report = null;
/** A kiválasztott új hely; a könyvelést külön gomb indítja. */
let target = null;
let wasResolvable = null;

const { content, refresh } = startScreen({
    load: (get) => get(PATH),
    render(data) {
        report = data;
        const isNowResolvable = isResolvable();
        render();
        if (isNowResolvable !== wasResolvable) {
            wasResolvable = isNowResolvable;
            nextStep();
        }
    },
});
const scanner = createScanner(content);
const isOpen = () => report.status === 'OPEN';
const isResolvable = () => canResolve && isOpen() && report.obstacle === null;

const itemCard = el('div', { class: 'chosen' });
const notes = el('div');
const picker = targetPicker({
    scanner,
    label: 'Új, elég nagy hely',
    onPick(barcode) {
        clearSaid();
        target = barcode;
        nextStep();
    },
});
const summary = el('div', { class: 'screen' });
const resolveBar = el('div', { class: 'action-bar' }, button('', resolve, 'button-main'));
const cancelButton = button('Az áru mégis elfér', cancel);
const details = el('div', { class: 'screen' });
content.append(backLink('/m/no-fit', 'Jelzések'), itemCard, notes, summary, resolveBar, cancelButton, picker.element, details);

function nextStep() {
    const isPicking = isResolvable() && target === null;
    const isReady = isResolvable() && target !== null;
    picker.element.hidden = !isPicking;
    summary.hidden = !isReady;
    resolveBar.hidden = !isReady;
    if (isPicking) {
        // A mező a lista és a visszavonás gombja fölé kerül: ez a fő teendő.
        summary.after(picker.element);
        picker.activate();
        return;
    }
    scanner.deactivate();
    if (isReady) {
        showSummary();
        resolveBar.querySelector('button').focus();
    }
}

function showSummary() {
    const isEmpty = report.standard_quantity === 0;
    const text = isEmpty
        ? `Áthelyezni nem kell. A kolliból kb. ${pieces(report.quantity)} kerül oda.`
        : `Utána a kolliból még kb. ${pieces(report.quantity)} kerül oda.`;
    const box = isEmpty
        ? goal('A cikk új helye:', target) : goal(`${pieces(report.standard_quantity)} áthelyezése ${report.standard_location} helyről ide:`, target);
    box.append(el('p', {}, text));
    resolveBar.querySelector('button').textContent = isEmpty ? 'Új hely rögzítése' : 'Áthelyezés indítása';
    summary.replaceChildren(
        box,
        button('Másik hely', () => {
            clearSaid();
            target = null;
            nextStep();
        }));
}

function render() {
    itemCard.replaceChildren(...itemLines(report),
        el('p', { class: 'wide' }, `${pieces(report.quantity)} a kolliban. Méret: ${dimensionsText(report.dimensions)}`));
    notes.replaceChildren();
    if (!isOpen()) {
        notes.append(el('div', { class: 'message next-step' },
            el('p', {}, `${STATUSES[report.status] ?? report.status}: ${report.closed_by ?? ''}${report.closed_at === null ? '' : `, ${localTime(report.closed_at)}`}.`),
            ...(report.transfer_id === null ? [] : transferLink(report.transfer_id))));
    } else if (report.obstacle !== null) {
        notes.append(problemBox(report.obstacle));
    } else if (!canResolve) {
        notes.append(el('p', { class: 'message' }, 'Az árut hagyja a kolliban. A jelzést a trouble shooter rendezi.'));
    }
    cancelButton.hidden = !isOpen();
    if (target !== null && isResolvable()) {
        showSummary();
    }
    const opening = report.package_id === null ? null : packageAction(report.package_id);
    details.replaceChildren(facts([
        ['Állapot', STATUSES[report.status] ?? report.status],
        ['Kolli', report.package_number],
        ['Standard hely', report.standard_location],
        ['Készlet a standard helyen', pieces(report.standard_quantity)],
        ['Ebből foglalt', pieces(report.standard_reserved_quantity)],
        ['Az új helyen várható', report.total_quantity === null ? null : pieces(report.total_quantity)],
        ['Jelezte', report.reported_by],
        ['Időpont', localTime(report.reported_at)],
    ]), ...(opening === null ? [] : [button(opening.label, opening.run)]));
}

function transferLink(id) {
    const action = problemAction({ code: 'ITEM_IN_TRANSFER', details: { task_id: id } });
    return action === null ? [] : [button(action.label, action.run)];
}

async function resolve() {
    clearSaid();
    const chosen = target;
    const label = `${pieces(report.standard_quantity)} ${report.item_number}, ${report.standard_location} → ${chosen}`;
    try {
        await scanner.run(async () => {
            const { data, prefix } = await book(`${PATH}/resolve`, { target: chosen }, label);
            target = null;
            await refresh();
            const id = data === null ? report.transfer_id : data.task_id;
            say(`${prefix}${id === null
                ? `A cikk új helye: ${chosen}. A kolliban maradt áru oda betárolható.` : `Az áthelyezés elindult: ${chosen}.`}`, {
                kind: 'success', action: id === null ? null : { label: 'Áthelyezés megnyitása', run: () => leave(`/m/transfers/${id}`) },
            });
        });
    } catch (error) {
        await refresh();
        if (isResolvable() && error.code?.startsWith('LOCATION_')) {
            target = null;
            nextStep();
            picker.reject(chosen, error);
        } else {
            sayError(error, { action: problemAction(error) });
        }
    }
}

async function cancel() {
    if (!await confirmAction({
        title: 'Az áru mégis elfér',
        text: `${pieces(report.quantity)} ${report.item_number}: a jelzés visszavonása után a cikk újra mozgatható, a kolliban maradt áru helye: ${report.standard_location}. Visszavonja a jelzést?`,
        confirmLabel: 'Jelzés visszavonása',
    })) {
        return;
    }
    clearSaid();
    try {
        await scanner.run(async () => {
            const { prefix } = await book(`${PATH}/cancel`, {}, `${pieces(report.quantity)} ${report.item_number}, kolli: ${report.package_number}`);
            await refresh();
            say(`${prefix}A jelzés visszavonva. Az áru betárolható: ${report.standard_location}.`, { kind: 'success' });
        });
    } catch (error) {
        sayError(error);
        await refresh();
    }
}
