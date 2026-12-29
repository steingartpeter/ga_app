/*
 * Az irodai lapok műveletei: ablak a következménnyel és a kötelező szöveggel, küldés, majd újratöltés. Az oldal a
 * kiszolgálón, adattal együtt készül, ezért minden eredmény után a friss állapotát kell mutatni.
 */
import { request } from '../core/api.js';
import { openDialog } from '../core/dialog.js';
import { el, leave } from '../core/dom.js';
import { FieldErrors, onSubmit } from '../core/form.js';
import { withNotice } from '../core/message.js';
import { startPage } from '../core/page.js';
import { submitOnce } from '../core/pending.js';

const MAX_TEXT = 500;

/** Más már elvégezte: a művelet itt nem ismételhető, a friss lapon a gombja sem látszik. */
const ALREADY_CHANGED = ['NOTICE_STATUS_NOT_ALLOWED', 'UNKNOWN_GOODS_CLOSED', 'RECEIPT_NOT_VALID', 'FILE_STATUS_NOT_ALLOWED', 'PACKAGE_DONE'];

/** A lap címe a szűrőkkel, a lapszámmal és az űrlap kezdőértékeivel együtt. */
const here = () => location.pathname + location.search;

/** Friss lap a művelet eredményével. */
export const reloadWith = (notice) => leave(withNotice(here(), notice));

/** Az átvétel javítása kétféleképpen végződhet; minden más művelet eredménye egyforma. */
export const correctionNotice = (data) => (data.count_request_id === null ? 'receipt-corrected' : 'receipt-count');

/**
 * Az oldal indítása és a műveletgombok bekötése.
 * @param {Object<string, (data: DOMStringMap) => object>} actions a gomb data-action értéke → az askAndSend() beállításai
 */
export function startOffice(actions = {}) {
    startPage({
        // Hibánál semmi nem változott, és a lap az imént töltődött be: ott az üzenet marad.
        onPendingSettled({ data, error }) {
            if (data !== undefined) {
                reloadWith((data.count_request_id ?? null) === null ? 'pending-recorded' : 'receipt-count');
            } else if (error.code === 'REQUEST_ALREADY_RECORDED') {
                reloadWith('pending-recorded');
            }
        },
    });
    document.querySelectorAll('[data-action]').forEach((button) => {
        button.addEventListener('click', () => askAndSend(actions[button.dataset.action](button.dataset)));
    });
}

/** request_id azonosítós művelet; bizonytalan kimenetelnél a core/pending.js ablaka dönt. */
export const booking = (path, label, body = () => ({}), notice) => async (values) => {
    try {
        const { data } = await submitOnce(path, body(values), label);
        return typeof notice === 'function' ? notice(data) : notice;
    } catch (error) {
        if (error.code === 'REQUEST_ALREADY_RECORDED') {
            return 'pending-recorded';
        }
        throw error;
    }
};

/** Igaz: ezen a lapon egy request_id nélküli küldés eredménye ismeretlen; az ablak bezárása után is számít. */
let isUncertain = false;

/**
 * request_id nélküli művelet: bizonytalan kimenetelnél az oldal újratöltése mutatja az állapotot. Ha a felhasználó
 * mégis újra küldi, a megváltozott állapotot a saját előző küldése is okozhatta.
 */
export const plainRequest = (path, body, notice) => async (values) => {
    try {
        await request('POST', path, { body: body(values) });
        return notice;
    } catch (error) {
        if (isUncertain && ALREADY_CHANGED.includes(error.code)) {
            return 'possibly-done';
        }
        isUncertain ||= error.outcomeUnknown === true;
        throw error;
    }
};

/** Többsoros mező. A kiszolgáló sortörést nem fogad, ezért az szóközként megy el. */
export function textField(name, label, required) {
    return {
        name,
        label,
        input: el('textarea', { rows: '3', maxlength: String(MAX_TEXT) }),
        hint: `Kötelező, legfeljebb ${MAX_TEXT} karakter.`,
        read(input) {
            const text = input.value.replace(/\s+/g, ' ').trim();
            FieldErrors.throwIfAny(text === '' ? { [name]: required } : {});
            return text;
        },
    };
}

/** Egysoros mező; üresen null, ha nem kötelező. revealedBy: a mezőt csak ez a hibakód kéri el, addig rejtett. */
export function lineField(name, label, { required = null, hint = null, revealedBy = null, attributes = {} } = {}) {
    return {
        name,
        label,
        hint,
        revealedBy,
        input: el('input', { type: 'text', maxlength: '64', autocomplete: 'off', autocapitalize: 'none', spellcheck: 'false', ...attributes }),
        read(input) {
            const text = input.value.trim();
            FieldErrors.throwIfAny(text === '' && required !== null ? { [name]: required } : {});
            return text === '' ? null : text;
        },
    };
}

/**
 * Egy művelet ablaka. Siker és időközben megváltozott állapot után a lap újratöltődik, hibánál az ablak a kitöltött
 * mezőkkel nyitva marad.
 * @param {{title: string, subject: string, text: string, fields?: object[], confirmLabel: string, isDangerous?: boolean,
 *     send: (values: object) => Promise<string>, errorFields?: Object<string, string>}} action
 *     send: a siker utáni üzenet kulcsa; errorFields: hibakód → mező
 */
export function askAndSend({ title, subject, text, fields = [], confirmLabel, isDangerous = false, send, errorFields = {} }) {
    const cancel = el('button', { type: 'button', class: 'button-secondary' }, 'Mégse');
    const places = new Map(fields.map((field) => [field.name, fieldElement(field)]));
    // Rejtett mezőnél a hiba sem látszana, ezért addig az ablak tetején jelenik meg.
    const isShown = (name) => places.get(name)?.hidden === false;
    const shownErrorFields = Object.fromEntries(Object.entries(errorFields).filter(([, name]) => isShown(name)));
    const form = el('form', { class: 'form', method: 'post', novalidate: true },
        el('p', { class: 'subject' }, subject),
        el('p', {}, text),
        el('div', { 'data-form-message': true, role: 'alert' }),
        ...places.values(),
        el('div', { class: 'dialog-actions' }, cancel, el('button', { type: 'submit', class: isDangerous ? 'button-danger' : false }, confirmLabel)));
    const { close, setLocked } = openDialog({ title, content: [form] });
    cancel.addEventListener('click', () => close());
    const setSending = (isSending) => {
        setLocked(isSending);
        cancel.disabled = isSending;
        fields.forEach(({ input }) => { input.readOnly = isSending; });
    };

    onSubmit(form, async () => {
        const values = readAll(fields.filter(({ name }) => isShown(name)));
        setSending(true);
        try {
            const notice = await send(values);
            await reloadWith(notice);
        } catch (error) {
            if (ALREADY_CHANGED.includes(error.code)) {
                await reloadWith('already-changed');
            }
            const requested = fields.find(({ revealedBy }) => revealedBy === error.code);
            if (requested !== undefined) {
                places.get(requested.name).hidden = false;
                Object.assign(shownErrorFields, errorFields);
            }
            throw error;
        } finally {
            setSending(false);
        }
    }, {
        fields: shownErrorFields,
        onError: (error) => ({
            ...(error.outcomeUnknown && {
                text: 'Hiba történt, ezért nem tudni, hogy a művelet végbement-e. Töltse újra az oldalt, és ellenőrizze az állapotot.',
            }),
            ...(typeof error.code === 'string' && error.kind === undefined && {
                action: { label: 'Oldal újratöltése', run: () => leave(here()) },
            }),
        }),
    });
}

/** Minden mező hibája egyszerre látszik. */
export function readAll(fields) {
    const values = {};
    const errors = {};
    for (const { name, input, read } of fields) {
        try {
            values[name] = read(input);
        } catch (error) {
            if (!(error instanceof FieldErrors)) {
                throw error;
            }
            Object.assign(errors, error.errors);
        }
    }
    FieldErrors.throwIfAny(errors);
    return values;
}

function fieldElement({ name, label, hint = null, input, revealedBy = null }) {
    const id = `field-${name}`;
    input.id = id;
    input.name = name;
    input.setAttribute('aria-describedby', `${hint === null ? '' : `${id}-hint `}${id}-error`);
    return el('div', { class: 'field', hidden: revealedBy !== null },
        el('label', { for: id }, label),
        input,
        ...(hint === null ? [] : [el('p', { class: 'hint', id: `${id}-hint` }, hint)]),
        el('p', { class: 'field-error', id: `${id}-error`, 'data-error-for': name }));
}
