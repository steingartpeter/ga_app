import { openDialog } from '../core/dialog.js';
import { el, localTime } from '../core/dom.js';

/**
 * A kiadott ideiglenes jelszó egyszeri megjelenítése. Bezárás után a jelszó sehol nem marad az oldalban.
 * @param {{user: object, temporary_password: string, expires_at: string}} issued
 */
export async function showTemporaryPassword(issued) {
    const password = el('input', {
        id: 'temporary-password', class: 'secret', type: 'text', readonly: true, autocomplete: 'off', spellcheck: 'false',
        value: issued.temporary_password,
    });
    const copy = el('button', { type: 'button', class: 'button-secondary' }, 'Másolás');
    const status = el('p', { role: 'status', class: 'hint' });
    const close = el('button', { type: 'button' }, 'Átadtam, bezárás');
    const { close: closeDialog, closed } = openDialog({
        title: 'Ideiglenes jelszó',
        content: [
            el('p', {}, el('strong', {}, `${issued.user.display_name} (${issued.user.username})`)),
            el('div', { class: 'field' },
                el('label', { for: 'temporary-password' }, 'Ideiglenes jelszó'),
                el('div', { class: 'input-group' }, password, copy),
                status),
            el('p', { class: 'message message-warning' },
                'A jelszó most látható utoljára: bezárás után nem olvasható vissza, csak új adható helyette. Csak a felhasználónak adja át, személyesen.'),
            el('p', {}, `Érvényes eddig: ${localTime(issued.expires_at)}. Az első belépéskor a felhasználónak le kell cserélnie.`),
            el('div', { class: 'dialog-actions' }, close),
        ],
        isDismissible: false,
    });
    password.addEventListener('focus', () => password.select());
    copy.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(password.value);
            status.textContent = 'A jelszó a vágólapon van.';
        } catch {
            // A vágólap csak HTTPS-en és engedéllyel érhető el.
            password.focus();
            status.textContent = 'A másolás nem engedélyezett. A jelszó ki van jelölve, másolja a Ctrl+C billentyűkkel.';
        }
    });
    close.addEventListener('click', () => closeDialog());
    password.focus();
    await closed;
    password.value = '';
    password.removeAttribute('value');
}
