import { el, leavingByCode } from './dom.js';

let sequence = 0;

/**
 * Az ablakot zárolt állapotában csak a felület zárhatja be. A closedby attribútum az Esc-et és az Android vissza
 * gesztusát tiltja; a régebbi böngésző a második Esc-re a cancel esemény tiltása ellenére is bezárná, ezért a billentyű
 * is tiltott, és a mégis bezárult ablak újra megnyílik. Az oldal elhagyása előtt a böngésző rákérdez.
 * @returns {(isLocked: boolean) => void} a zárolás kapcsolója
 */
export function guardDialog(dialog) {
    let isLocked = false;
    const preventWhenLocked = (event) => {
        if (isLocked) {
            event.preventDefault();
        }
    };
    dialog.addEventListener('cancel', preventWhenLocked);
    dialog.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            preventWhenLocked(event);
        }
    });
    dialog.addEventListener('close', (event) => {
        if (isLocked) {
            event.stopImmediatePropagation();
            dialog.showModal();
        }
    });
    const confirmLeaving = (event) => {
        if (!leavingByCode()) {
            event.preventDefault();
        }
    };
    return (value) => {
        isLocked = value;
        dialog.setAttribute('closedby', value ? 'none' : 'closerequest');
        (value ? addEventListener : removeEventListener)('beforeunload', confirmLeaving);
    };
}

/**
 * Ablak a böngésző saját párbeszédablakával; bezáráskor a tartalmával együtt kikerül az oldalból.
 * @param {{title: string, content: (Node|string)[], isDismissible?: boolean}} options isDismissible: Esc billentyűvel
 *     bezárható-e
 * @returns {{close: (value?: string) => void, closed: Promise<string>}} closed: a close() értéke, Esc után üres
 */
export function openDialog({ title, content, isDismissible = true }) {
    const id = `dialog-title-${++sequence}`;
    const dialog = el('dialog', { class: 'dialog', 'aria-labelledby': id }, el('h2', { id }, title), ...content);
    const lock = guardDialog(dialog);
    lock(!isDismissible);
    const closed = new Promise((resolve) => {
        dialog.addEventListener('close', () => {
            dialog.remove();
            resolve(dialog.returnValue);
        });
    });
    document.body.append(dialog);
    dialog.showModal();
    return {
        close(value = '') {
            lock(false);
            dialog.close(value);
        },
        closed,
    };
}

/** Megerősítés kérése; a szöveg nevezze meg a konkrét tételt. @returns {Promise<boolean>} */
export async function confirmAction({ title, text, confirmLabel, isDangerous = false }) {
    // Az első gomb kapja a fókuszt, ezért egy véletlen Enter nem indít műveletet.
    const cancel = el('button', { type: 'button', class: 'button-secondary' }, 'Mégse');
    const confirm = el('button', { type: 'button', class: isDangerous ? 'button-danger' : false }, confirmLabel);
    const { close, closed } = openDialog({
        title,
        content: [el('p', {}, text), el('div', { class: 'dialog-actions' }, cancel, confirm)],
    });
    cancel.addEventListener('click', () => close());
    confirm.addEventListener('click', () => close('confirmed'));
    return await closed === 'confirmed';
}
