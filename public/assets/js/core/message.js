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
    'notice-closed': 'Az eltérést lezárta. A tulajdonos a tényleges mennyiségekről kap visszajelzést.',
    'notice-reopened': 'Az avizó újra folyamatban van, az átvétel a raktári felületen folytatható.',
    'notice-cancelled': 'A kézi avizót megszüntette.',
    'shipment-closed': 'A meg nem érkezett szállítmányt lezárta.',
    'shipment-cancelled': 'A szállítmányt visszavonta.',
    'goods-resolved': 'Az ismeretlen áru jelzését lezárta.',
    'package-added': 'A kollit felvette az avizóra.',
    'line-added': 'A tételt felvette a kollira.',
    'receipt-corrected': 'Az átvételt a valós darabszámra javította.',
    'receipt-count': 'Készletmozgás nem történt, leltárkérés készült.',
    'pending-recorded': 'A művelet rögzítve van.',
    'file-restarted': 'A fájl a következő ütemezett futáskor kerül sorra.',
    'file-rejected': 'A fájlt elvetette.',
    'item-created-restart': 'A cikket felvette. Ha minden hiányzó cikk megvan, indítsa újra a fájlt.',
    'item-created-wait': 'A cikket felvette. A fájlt az adminisztrátor indítja újra.',
};
const WARNINGS = {
    'already-changed': 'Az állapot közben megváltozott, ezért a művelet már nem végezhető el. A friss adatok láthatók.',
    'possibly-done': 'Az előző küldés végbemehetett. A friss állapot látható.',
};

/** A cím a visszajelzés kulcsával; a többi paramétere megmarad, a korábbi kulcs lecserélődik. */
export function withNotice(path, notice) {
    const url = new URL(path, location.origin);
    url.searchParams.set('notice', notice);
    return url.pathname + url.search;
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
    } else if (Object.hasOwn(WARNINGS, notice)) {
        showMessage(document.getElementById('page-message'), WARNINGS[notice], { kind: 'warning' });
    }
}
