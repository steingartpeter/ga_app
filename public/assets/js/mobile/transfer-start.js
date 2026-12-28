import { el, leave, pieces } from '../core/dom.js';
import { createScanner, ScanRejected } from './scan.js';
import { backLink, book, button, clearSaid, read, say, sayError, startScreen } from './screen.js';
import { goal, isPaused, itemLines, problemAction, problemText, targetPicker } from './stock.js';

/** A beolvasott standard hely cikke és teljes mennyisége, majd a kiválasztott új hely. */
let source = null;
let target = null;

const { content } = startScreen({ render: () => nextStep() });
const scanner = createScanner(content);

const sourceField = scanner.codeField({
    id: 'source',
    label: 'A cikk standard helye',
    async onScan(code) {
        clearSaid();
        const place = await read(`/api/stock/location?${new URLSearchParams({ barcode: code })}`);
        if (place.type !== 'STORAGE' || place.assigned_item === null) {
            throw new ScanRejected(place.type === 'STORAGE'
                ? `A(z) ${place.barcode} helyhez nincs cikk rendelve.`
                : `A(z) ${place.barcode} nem standard hely.`);
        }
        const quantity = place.stock.reduce((sum, row) => sum + row.quantity, 0);
        if (quantity === 0) {
            throw new ScanRejected(`A(z) ${place.barcode} helyen nincs áthelyezhető készlet.`);
        }
        if (place.transfer_obstacle !== null) {
            throw Object.assign(new ScanRejected(problemText(place.transfer_obstacle)), { problem: place.transfer_obstacle });
        }
        source = { barcode: place.barcode, item: place.assigned_item, quantity };
        nextStep();
    },
    onError: ({ problem }) => (problem === undefined ? {} : { action: problemAction(problem) }),
});
const picker = targetPicker({
    scanner,
    label: 'Új, szabad standard hely',
    onPick(barcode) {
        clearSaid();
        target = barcode;
        nextStep();
    },
});
const card = el('div', { class: 'chosen' });
const summary = el('div', { class: 'screen' });
const startBar = el('div', { class: 'action-bar' }, button('Áthelyezés indítása', start, 'button-main'));
content.append(backLink('/m/transfers', 'Áthelyezések'), sourceField.element, card, picker.element, summary, startBar);

function nextStep() {
    sourceField.element.hidden = source !== null;
    card.hidden = source === null;
    picker.element.hidden = source === null || target !== null;
    summary.hidden = target === null;
    startBar.hidden = target === null;
    if (source === null) {
        sourceField.activate();
        return;
    }
    card.replaceChildren(...itemLines(source.item), el('p', {}, source.barcode, el('strong', {}, pieces(source.quantity))),
        el('div', { class: 'chosen-actions' }, button('Másik cikk', () => {
            clearSaid();
            clear();
            nextStep();
        })));
    if (target === null) {
        picker.activate();
        return;
    }
    scanner.deactivate();
    summary.replaceChildren(
        goal(`A teljes ${pieces(source.quantity)} áthelyezése ide:`, target),
        el('p', { class: 'hint' }, 'A készlet csak akkor változik, amikor a raktári dolgozó igazolja az áthelyezést. Addig a forráshelyről nem lehet szedni.'),
        button('Másik új hely', () => {
            clearSaid();
            target = null;
            nextStep();
        }));
    startBar.querySelector('button').focus();
}

function clear() {
    source = null;
    target = null;
    sourceField.clear();
}

async function start() {
    clearSaid();
    const { item, barcode, quantity } = source;
    const chosen = target;
    const text = `${pieces(quantity)} ${item.item_number}, ${barcode} → ${chosen}`;
    try {
        await scanner.run(async () => {
            const { data, prefix } = await book('/api/transfers', { item_id: item.item_id, target: chosen }, text);
            clear();
            nextStep();
            say(`${prefix}Áthelyezés elindítva: ${text}.`, {
                kind: 'success', action: data === null ? null : { label: 'Áthelyezés megnyitása', run: () => leave(`/m/transfers/${data.task_id}`) },
            });
        });
    } catch (error) {
        if (error.code?.startsWith('LOCATION_')) {
            target = null;
            nextStep();
            picker.reject(chosen, error);
        } else {
            sayError(error, isPaused(error) ? { text: problemText(error), action: problemAction(error) } : {});
        }
    }
}
