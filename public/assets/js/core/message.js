import { el, leave } from './dom.js';

/**
 * Üzenet egy aria-live vagy role="alert" jelölésű, az oldalon eleve ott lévő tárolóba.
 * @param {{kind?: 'info'|'success'|'warning'|'error', action?: {label: string, run: Function}}} options
 */
export function showMessage(container, text, { kind = 'info', action = null } = {}) {
    const message = el('div', { class: `message message-${kind}` }, el('p', {}, text));
    if (action !== null) {
        const button = el('button', { type: 'button', class: 'button-secondary' }, action.label);
        button.addEventListener('click', action.run);
        message.append(button);
    }
    container.replaceChildren(message);
    message.scrollIntoView({ block: 'nearest' });
}

export function clearMessage(container) {
    container.replaceChildren();
}

/** Hiba szövege; a belépési korlátnál a hátralévő idővel. */
export function describe(error) {
    const seconds = error.details?.retry_after_seconds;
    if (error.code === 'LOGIN_LOCKED' && Number.isInteger(seconds)) {
        const wait = seconds < 60 ? 'egy percen belül' : `${Math.ceil(seconds / 60)} perc múlva`;
        return `Túl sok hibás próbálkozás, ezért a belépés átmenetileg zárolt. Újra próbálhatja ${wait}. Sürgős esetben az adminisztrátor feloldhatja.`;
    }
    if (typeof error.code !== 'string') {
        return 'Váratlan hiba történt a felületen. Töltse újra az oldalt.';
    }
    return error.message;
}

/**
 * Hiba megjelenítése. Saját szöveg mellett is látszik a hibaazonosító, különben a hiba nem kereshető ki a naplóból.
 * Az error.kind más megjelenést kér, ha a művelet szándékosan vagy eredménnyel zárult.
 * @param {{text?: string, action?: {label: string, run: Function}}} options a hívó szövege és teendője
 */
export function showError(container, error, options = {}) {
    if (error.code === 'USER_CHANGED') {
        // A core/api.js ilyenkor a teljes lapot az újratöltés gombjára cserélte; a container már nincs az oldalon.
        return;
    }
    const id = error.details?.error_id;
    let text = options.text ?? describe(error);
    if (typeof id === 'string' && !text.includes(id)) {
        text += ` Hibaazonosító: ${id}`;
    }
    const reload = { label: 'Oldal újratöltése', run: () => leave(location.pathname + location.search) };
    showMessage(container, text, { kind: error.kind ?? 'error', action: options.action ?? (error.code === 'CSRF_INVALID' ? reload : null) });
}

/* Az átlépés utáni visszajelzés: a címben csak egy kulcs utazik, a szöveg mindig innen való. */
const NOTICES = {
    'logged-out': 'Kijelentkezett.',
    'password-changed': 'A jelszó megváltozott.',
    'user-saved': 'A módosításokat elmentettük.',
    'user-unlocked': 'A zárolás feloldva, a felhasználó újra beléphet.',
    'user-deactivated': 'A felhasználó inaktív, és minden eszközén kilépett.',
    'user-reactivated': 'A felhasználó újra aktív.',
};

export function withNotice(path, notice) {
    return `${path}?notice=${notice}`;
}

export function showNotice() {
    const url = new URL(location.href);
    const notice = url.searchParams.get('notice');
    if (notice === null) {
        return;
    }
    url.searchParams.delete('notice');
    history.replaceState(null, '', url);
    if (Object.hasOwn(NOTICES, notice)) {
        showMessage(document.getElementById('page-message'), NOTICES[notice], { kind: 'success' });
    }
}
