import { el, leavingByCode } from './dom.js';
import { dropScanTail } from './keys.js';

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
        // A core/api.js zárolása az ablakot bezárás nélkül veszi ki az oldalból; azután nincs mit félteni.
        if (!leavingByCode() && dialog.isConnected) {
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
 * @returns {{close: (value?: string) => void, closed: Promise<string>, focusTitle: () => void,
 *     setLocked: (isLocked: boolean) => void}} closed: a close() értéke, Esc után üres; focusTitle: olyan ablakhoz, amelynek
 *     egyik gombja sem ártalmatlan; setLocked: küldés idejére az ablak bezárásának tiltása
 */
export function openDialog({ title, content, isDismissible = true }) {
    const id = `dialog-title-${++sequence}`;
    const heading = el('h2', { id }, title);
    const dialog = el('dialog', { class: 'dialog', 'aria-labelledby': id }, heading, ...content);
    const lock = guardDialog(dialog);
    lock(!isDismissible);
    const closed = new Promise((resolve) => {
        dialog.addEventListener('close', () => {
            dialog.remove();
            resolve(dialog.returnValue);
        });
    });
    document.body.append(dialog);
    dropScanTail();
    dialog.showModal();
    return {
        close(value = '') {
            lock(false);
            dialog.close(value);
        },
        closed,
        setLocked: lock,
        focusTitle() {
            // Csak itt fókuszálható: a showModal() különben minden ablaknál a címre állna az első gomb helyett.
            heading.tabIndex = -1;
            heading.focus();
        },
    };
}

/** Megerősítés kérése; a szöveg nevezze meg a konkrét tételt. @returns {Promise<boolean>} */
export async function confirmAction({ title, text, confirmLabel, cancelLabel = 'Mégse', isDangerous = false }) {
    // Az első gomb kapja a fókuszt, ezért egy véletlen Enter nem indít műveletet.
    const cancel = el('button', { type: 'button', class: 'button-secondary' }, cancelLabel);
    const confirm = el('button', { type: 'button', class: isDangerous ? 'button-danger' : false }, confirmLabel);
    const { close, closed } = openDialog({
        title,
        content: [el('p', {}, text), el('div', { class: 'dialog-actions' }, cancel, confirm)],
    });
    cancel.addEventListener('click', () => close());
    confirm.addEventListener('click', () => close('confirmed'));
    return await closed === 'confirmed';
}
