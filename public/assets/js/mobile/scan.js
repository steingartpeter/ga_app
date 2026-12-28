/*
 * Szkennelés: az olvasó billentyűzetként ír, és a kód végén Entert küld. Egy képernyőhöz egy szkenner tartozik, amelynek
 * egyszerre egy mezője aktív. A beolvasott kód változatlanul jut a képernyőhöz: nincs nagybetűsítés és levágás.
 */
import { el } from '../core/dom.js';
import { dropKey, isTextField, SCAN_GAP_MS, scanKey } from '../core/keys.js';
import { clearMessage, showError, showMessage } from '../core/message.js';

const BUSY = 'Várja meg az előző művelet végét.';
const NOT_EXPECTED = 'Most nem kód következik. A beolvasott kódot nem használtuk fel.';
const LOOKS_LIKE_CODE = 'Ez vonalkódnak tűnik, nem darabszámnak.';
const MAX_DIGITS = 5;

/** A képernyő elutasítja a beolvasott kódot: a szöveg a mezőnél jelenik meg, és a kód újra beolvasható. */
export class ScanRejected extends Error {
    code = 'SCAN_REJECTED';
}

/**
 * @param {HTMLElement} root a képernyő tartalma; művelet közben a gombjai inaktívak
 */
export function createScanner(root) {
    /** Az aktív szkennelt mező, vagy null, ha most nem kód következik. */
    let active = null;
    let isBusy = false;
    let lastCode = null;
    /** Egy eldobott szkennelés utolsó karakterének ideje; a maradéka nem kerülhet csonka kódként a mezőbe. */
    let droppedAt = null;
    let dropReason = BUSY;
    const notice = el('div', { class: 'scan-notice', role: 'alert' });
    root.append(notice);

    // A window elfogó szakasza minden más kezelőt megelőz, így művelet közben az Enter gombot sem nyomhat meg.
    addEventListener('keydown', onKey, { capture: true });

    function onKey(event) {
        const kind = scanKey(event);
        const isEnter = kind === 'enter';
        if (kind === null || !root.isConnected) {
            return;
        }
        if (document.querySelector('dialog[open]') !== null) {
            // Az ablak billentyűit a core/keys.js szűri; ha közben bezárul, a kód vége a lap mezőjébe sem kerülhet.
            droppedAt = isEnter ? null : event.timeStamp;
            return;
        }
        const isTail = droppedAt !== null && event.timeStamp - droppedAt < SCAN_GAP_MS;
        if (isBusy || isTail) {
            dropKey(event);
            const isScan = droppedAt !== null;
            droppedAt = isEnter ? null : event.timeStamp;
            dropReason = isBusy ? BUSY : dropReason;
            // Egyetlen Enter nem szkennelés: nyomva tartott billentyű vagy az olvasó második sorvége.
            if (isEnter && isScan) {
                signalError();
                showMessage(notice, dropReason, { kind: 'warning' });
            }
            return;
        }
        droppedAt = null;
        // A legördülő lista a karakterekre másik elemre ugrana, ezért oda szkennelés nem érkezhet.
        if ((isTextField(event.target) && !event.target.matches('select')) || isEnter || event.key === ' ') {
            return;
        }
        if (active === null) {
            // Például a darabszám lépésénél, ha a fókusz egy gombon áll: a kód záró Entere nem könyvelhet.
            dropKey(event);
            droppedAt = event.timeStamp;
            dropReason = NOT_EXPECTED;
        } else {
            // A fókusz váltása után a böngésző ezt a karaktert is már a mezőbe írja.
            active.focus();
        }
    }

    /**
     * Művelet, amely alatt a képernyő foglalt: a gombok inaktívak, a beérkező szkennelés elvész. Az onScan már ebben fut;
     * a gombbal indított művelet, például a submitOnce(), külön kéri.
     * @template T
     * @param {() => Promise<T>} work
     * @returns {Promise<T>}
     */
    async function run(work) {
        if (isBusy) {
            throw new ScanRejected(BUSY);
        }
        isBusy = true;
        clearMessage(notice);
        root.setAttribute('aria-busy', 'true');
        const buttons = [...root.querySelectorAll('button:not(:disabled)')];
        buttons.forEach((button) => { button.disabled = true; });
        try {
            return await work();
        } finally {
            isBusy = false;
            root.removeAttribute('aria-busy');
            buttons.forEach((button) => { button.disabled = false; });
            if (!isTextField(document.activeElement)) {
                active?.focus();
            }
        }
    }

    /**
     * Szkennelt mező. Az onScan a kódot kapja; ha hibát dob, a mező aktív marad, a szöveg kijelölve. Siker után az onScan
     * aktiválja a következő lépést; enélkül ugyanez a mező várja a következő kódot.
     * @param {{id: string, label: string, onScan: (code: string) => Promise<void>|void,
     *     onError?: (error: Error) => (object|void), submitLabel?: string}} options onError: a showError beállításait
     *     adhatja vissza: más szöveget vagy egy gombot; submitLabel: a kézi beírás gombja olyan mezőnél, amelynek a
     *     beolvasása könyvel
     * @returns {{element: HTMLElement, input: HTMLInputElement, activate: () => void, clear: () => void,
     *     reject: (error: Error) => void}} reject: a kódot egy későbbi művelet utasította el
     */
    function codeField({ id, label, onScan, onError = () => {}, submitLabel = null }) {
        const input = el('input', {
            id, class: 'scan-input', type: 'text', inputmode: 'none', enterkeyhint: 'go', autocomplete: 'off',
            autocapitalize: 'off', autocorrect: 'off', spellcheck: 'false', 'aria-describedby': `${id}-status ${id}-error`,
        });
        const status = el('p', { class: 'hint', id: `${id}-status`, role: 'status' });
        const error = el('div', { id: `${id}-error`, role: 'alert' });
        const manual = el('button', { type: 'button', class: 'button-secondary', 'aria-pressed': 'false' }, 'Kézi beírás');
        const submitButton = el('button', { type: 'button', class: 'button-main', hidden: true }, submitLabel ?? '');
        const element = el('div', { class: 'field scan-field' },
            el('label', { for: id }, label), input, error, status, ...(submitLabel === null ? [] : [submitButton]), manual);
        const field = { input, focus };
        /** Igaz: a mező tartalmát már sikeresen feldolgoztuk, egy újabb Enter nem ismétli meg. */
        let isProcessed = false;

        function focus() {
            input.focus();
            input.select();
            reveal(input);
        }
        function clearError() {
            clearMessage(error);
            input.removeAttribute('aria-invalid');
        }
        function setManual(isManual) {
            input.inputMode = isManual ? 'text' : 'none';
            manual.setAttribute('aria-pressed', String(isManual));
            submitButton.hidden = !isManual;
        }
        function activate() {
            // Az előző lépésnél eldobott kódról szóló jelzés itt már félrevezetne.
            clearMessage(notice);
            active = field;
            focus();
        }
        function reject(failure) {
            // A visszavont vagy már rögzített művelet nem a kód hibája.
            if (failure.kind === undefined) {
                signalError();
                input.setAttribute('aria-invalid', 'true');
            }
            showError(error, failure, onError(failure) ?? {});
            activate();
        }

        input.addEventListener('focus', () => { active = field; });
        input.addEventListener('input', () => {
            isProcessed = false;
            clearError();
            clearMessage(notice);
        });
        manual.addEventListener('click', () => {
            setManual(manual.getAttribute('aria-pressed') === 'false');
            // A képernyő-billentyűzet csak új fókusznál veszi figyelembe a váltást.
            input.blur();
            activate();
        });
        input.addEventListener('keydown', (event) => {
            if (event.key !== 'Enter' || event.isComposing) {
                return;
            }
            event.preventDefault();
            if (!event.repeat) {
                submit();
            }
        });
        submitButton.addEventListener('click', submit);

        async function submit() {
            const code = input.value;
            if (code === '' || isProcessed) {
                activate();
                return;
            }
            clearError();
            lastCode = code;
            // Művelet közben a mező tartalma sem változhat, például beillesztéssel.
            input.readOnly = true;
            status.textContent = 'Feldolgozás…';
            let failure = null;
            try {
                await run(() => onScan(code));
                isProcessed = true;
                setManual(false);
            } catch (caught) {
                failure = caught;
                // Ami már rögzítve van, azt a mezőben maradt kód újabb Entere nem könyvelheti még egyszer.
                isProcessed = caught.code === 'REQUEST_ALREADY_RECORDED';
            }
            input.readOnly = false;
            status.textContent = '';
            if (failure !== null) {
                reject(failure);
            } else if (active === field) {
                focus();
            }
        }
        return {
            element,
            input,
            activate,
            reject,
            clear() {
                input.value = '';
                clearError();
            },
        };
    }

    /**
     * Darabszámmező: legfeljebb 99 999. Az Enter nem könyvel, és a mezőbe olvasott vonalkód nem lesz darabszám.
     * @param {{id: string, label: string, min?: number, onEnter?: () => void}} options onEnter: továbblépés, ha a
     *     képernyőnek van következő lépése; könyvelést nem indíthat
     * @returns {{element: HTMLElement, input: HTMLInputElement, activate: () => void, clear: () => void,
     *     read: () => number|null, reject: (text: string) => void}} read: a darabszám, vagy null, ha hibás; ilyenkor a hiba
     *     a mezőnél látszik; reject: a darabszámot a képernyő vagy egy későbbi művelet utasította el
     */
    function quantityField({ id, label, min = 1, onEnter = null }) {
        const input = el('input', {
            id, class: 'scan-input', type: 'text', inputmode: 'numeric', enterkeyhint: 'done', autocomplete: 'off',
            'aria-describedby': `${id}-error`,
        });
        const error = el('p', { class: 'field-error', id: `${id}-error`, role: 'alert' });
        const element = el('div', { class: 'field scan-field' }, el('label', { for: id }, label), input, error);

        function show(text) {
            error.textContent = text;
            if (text === '') {
                input.removeAttribute('aria-invalid');
            } else {
                input.setAttribute('aria-invalid', 'true');
            }
        }
        function read() {
            const text = findError(input.value, lastCode, min);
            if (text !== '') {
                reject(text);
                return null;
            }
            show('');
            return Number(input.value);
        }
        function reject(text) {
            show(text);
            signalError();
            input.focus();
            input.select();
            reveal(input);
        }

        // Olvasás közben a mező nem ürülhet ki, különben a kód utolsó számjegyei darabszámnak látszanának.
        input.addEventListener('input', () => show(input.value.length > MAX_DIGITS ? LOOKS_LIKE_CODE : ''));
        input.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') {
                event.preventDefault();
                if (onEnter === null || event.repeat) {
                    read();
                } else {
                    onEnter();
                }
            }
        });
        // Amíg a darabszám a soros, egy eltévedt szkennelés nem kerülhet az előző kód mezőjébe.
        input.addEventListener('focus', () => { active = null; });
        return {
            element,
            input,
            read,
            reject,
            activate() {
                clearMessage(notice);
                active = null;
                input.focus();
                input.select();
                reveal(input);
            },
            clear() {
                input.value = '';
                show('');
            },
        };
    }

    /** Most nem kód következik: a beérkező szkennelés jelzéssel elvész. */
    function deactivate() {
        active = null;
    }

    return { codeField, quantityField, run, deactivate };
}

/**
 * Az új lépés a képernyő tetejétől látszik, a teendővel együtt; ha a mező így sem fér ki, például hosszú hibaüzenet után,
 * a lap csak annyit gördül, hogy a mező látható legyen.
 */
export function reveal(input) {
    scrollTo(0, 0);
    input.scrollIntoView({ block: 'nearest' });
}

function findError(text, lastCode, min) {
    if (text === '') {
        return 'Adja meg a darabszámot.';
    }
    if (text.length > MAX_DIGITS || text === lastCode || /[^\d\s.,+-]/.test(text)) {
        return LOOKS_LIKE_CODE;
    }
    return /^(0|[1-9]\d*)$/.test(text) && Number(text) >= min ? '' : `A darabszám ${min} és 99 999 közötti egész szám legyen.`;
}

/** A hibahang csúcshangereje a teljes hangerőhöz képest. */
const ERROR_VOLUME = 0.08;

let audio = null;

/** Hang és rezgés a hibához: a dolgozó gyakran nem a képernyőt nézi. A szöveget mindig a hívó jeleníti meg. */
export function signalError() {
    if (!navigator.userActivation?.hasBeenActive) {
        // Használat előtt a böngésző mindkettőt tiltja.
        return;
    }
    navigator.vibrate?.([150, 80, 150]);
    try {
        audio ??= new AudioContext();
        audio.resume();
        const tone = audio.createOscillator();
        const volume = audio.createGain();
        const now = audio.currentTime;
        tone.type = 'sine';
        tone.frequency.value = 330;
        // Fokozatos fel- és lefutás: hirtelen kezdésnél és végnél a hang kattanna.
        volume.gain.setValueAtTime(0, now);
        volume.gain.linearRampToValueAtTime(ERROR_VOLUME, now + 0.04);
        volume.gain.linearRampToValueAtTime(0, now + 0.25);
        tone.connect(volume).connect(audio.destination);
        tone.start(now);
        tone.stop(now + 0.25);
    } catch {
        // Hangeszköz nélkül a szöveg és a rezgés marad.
    }
}
