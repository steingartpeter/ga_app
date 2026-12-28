import { confirmAction } from '../core/dialog.js';
import { el, localTime, pieces } from '../core/dom.js';
import { createScanner } from './scan.js';
import { backLink, book, button, can, clearSaid, facts, recordId, say, sayError, setTitle, startScreen, TELL_AUTHORIZED } from './screen.js';
import { blockedStatus, blockName, goal, itemLines, problemBox, problemText } from './stock.js';

const STATUSES = { PENDING: 'Nyitott', COMPLETED: 'Elvégezve', CANCELLED: 'Lemondva' };
const canBlock = can('stock.block');

let task = null;
let wasConfirmable = null;
/** Igaz: az előbb nem a kiírt célhelyet olvasták be. */
let isMisplaced = false;

const { content, refresh } = startScreen({
    async load(get) {
        const data = await get(`/api/blocks/${recordId}`);
        const { obstacle } = data;
        return { ...data, transfer: obstacle?.code === 'ITEM_IN_TRANSFER' ? await readTransfer(get, obstacle.details.task_id) : null };
    },
    render(data) {
        task = data;
        render();
        if (isConfirmable() !== wasConfirmable) {
            wasConfirmable = isConfirmable();
            nextStep();
        }
    },
});
const scanner = createScanner(content);
const isOpen = () => task.status === 'PENDING';
const isConfirmable = () => isOpen() && task.obstacle === null;
const subject = () => `${pieces(task.quantity)} ${task.item_number}, ${task.source} → ${task.target}`;

const headline = el('div');
const notes = el('div');
const itemCard = el('div', { class: 'chosen' });
const targetField = scanner.codeField({
    id: 'target',
    label: 'Célhely: a beolvasás igazol',
    submitLabel: 'Igazolás',
    onScan: (code) => confirm(code),
});
const cancelButton = button('Lemondás', cancel);
const details = el('div');
content.append(backLink('/m/blocks', 'Nyitott feladatok'), headline, notes, itemCard, targetField.element, cancelButton, details);

function nextStep() {
    targetField.element.hidden = !isConfirmable();
    if (isConfirmable()) {
        targetField.activate();
    } else {
        scanner.deactivate();
    }
}

function render() {
    setTitle(blockName(task.type));
    headline.hidden = !isConfirmable();
    headline.replaceChildren(isMisplaced
        ? goal('Nem ez a célhely. Vigye ide:', task.target)
        : goal(`Vigyen ${pieces(task.quantity)}-ot:`, `${task.source} → ${task.target}`));
    notes.hidden = isConfirmable();
    notes.replaceChildren(...(isOpen() ? obstacleBoxes() : [closedBox()]));
    itemCard.replaceChildren(...itemLines(task), el('p', { class: 'wide' }, `${pieces(task.quantity)}, ${blockedStatus(task).toLowerCase()}`));
    cancelButton.hidden = !canBlock || !isOpen();
    details.replaceChildren(facts([
        ['Állapot', STATUSES[task.status] ?? task.status],
        ['Forráshely', task.source],
        ['Célhely', task.target],
        ['Indította', `${task.started_by}, ${localTime(task.created_at)}`],
    ]));
}

function obstacleBoxes() {
    const { obstacle } = task;
    if (obstacle === null) {
        return [];
    }
    const place = obstacle.details?.expected_location;
    if (obstacle.code === 'WRONG_LOCATION' && place !== undefined) {
        return [problemBox(obstacle, `A cikk helye már ${place}. ${canBlock
            ? 'Mondja le a feladatot, és indítsa újra.' : `A feladatot le kell mondani. ${TELL_AUTHORIZED}`}`)];
    }
    const { transfer } = task;
    const box = problemBox(obstacle, transfer === null
        ? problemText(obstacle) : `A cikk mozgása szünetel. Áthelyezése folyamatban: ${transfer.source} → ${transfer.target}.`);
    if (canBlock) {
        box.append(el('p', {}, obstacle.code === 'ITEM_HAS_NO_FIT_REPORT'
            ? 'A feladat lemondható. Ha a cikk standard helyét érinti, a jelzés rendezése előtt le is kell mondani.'
            : 'A feladat lemondható.'));
    }
    return [box];
}

/** A folyó áthelyezés útvonala a megnevezéséhez; jog nélkül vagy közben lezárt feladatnál a kiszolgáló szövege marad. */
async function readTransfer(get, id) {
    try {
        return await get(`/api/transfers/${id}`);
    } catch (error) {
        if (error.status === 403 || error.status === 404) {
            return null;
        }
        throw error;
    }
}

function closedBox() {
    return el('div', { class: 'message next-step' },
        el('p', {}, `${STATUSES[task.status] ?? task.status}: ${subject()}.`),
        el('a', { class: 'button', href: '/m/blocks' }, 'Nyitott feladatok'),
        ...(canBlock ? [el('a', { class: 'button button-secondary', href: '/m/blocks/new' }, 'Új indítása')] : []));
}

async function confirm(code) {
    clearSaid();
    const { type } = task;
    try {
        const { prefix } = await book(`/api/${type === 'UNBLOCK' ? 'unblocks' : 'blocks'}/${recordId}/confirm`, { target: code }, subject());
        isMisplaced = false;
        await refresh();
        say(`${prefix}${pieces(task.quantity)} ${task.item_number} ${type === 'UNBLOCK' ? 'feloldva' : 'zárolva'}: ${task.target}.`, { kind: 'success' });
    } catch (error) {
        await refresh();
        if (!isConfirmable()) {
            // Az akadály vagy a lezárás oka már a képernyőn áll.
            sayError(error, isOpen() ? { text: 'A feladat most nem igazolható, a készlet nem változott.' } : {});
            return;
        }
        isMisplaced = error.code === 'WRONG_LOCATION';
        render();
        throw error;
    }
}

async function cancel() {
    if (!await confirmAction({
        title: `${blockName(task.type)} lemondása`,
        text: `${subject()}. Az árut hagyja az eredeti helyén. Ha már elvitte, előbb vigye vissza.`,
        cancelLabel: 'Mégse',
        confirmLabel: 'Lemondás',
        isDangerous: true,
    })) {
        return;
    }
    clearSaid();
    try {
        await scanner.run(async () => {
            const { prefix } = await book(`/api/blocks/${recordId}/cancel`, {}, subject());
            await refresh();
            say(`${prefix}${blockName(task.type)} lemondva. Az áru helye: ${task.source}.`, { kind: 'success' });
        });
    } catch (error) {
        sayError(error);
        await refresh();
    }
}
