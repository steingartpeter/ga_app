/*
 * Lejárt munkamenet a mobil felületen: a képernyő elhagyása nélkül kér jelszót, majd a core/api.js a függő kérést
 * változatlan törzzsel, így ugyanazzal a request_id azonosítóval küldi újra. A képernyőknek elég egyszer meghívniuk a
 * startRelogin() függvényt; a request() hívások lejáratkor maguktól várnak.
 */
import { login, loginPath, logout, onSessionExpired, passwordPath } from '../core/api.js';
import { openDialog } from '../core/dialog.js';
import { el, leave } from '../core/dom.js';
import { enablePasswordToggles, FieldErrors, onSubmit } from '../core/form.js';
import { showError } from '../core/message.js';
import { LOGOUT_UNKNOWN } from '../core/page.js';
import { pendingLabels } from '../core/pending.js';

/** Több egyszerre lejárt kérés is egyetlen belépésre vár. */
let pending = null;

export function startRelogin() {
    onSessionExpired(() => {
        pending ??= askPassword().finally(() => { pending = null; });
        return pending;
    });
}

async function askPassword() {
    // A név nem írható át: a megkezdett művelet csak a saját felhasználója nevében folytatódhat.
    const username = document.body.dataset.username;
    const password = el('input', {
        id: 'relogin-password', name: 'password', type: 'password', autocomplete: 'current-password', required: true,
        autofocus: true, 'aria-describedby': 'relogin-password-error',
    });
    const quit = el('button', { type: 'button', class: 'button-secondary' }, 'Megszakítás és kilépés');
    const form = el('form', { class: 'form', method: 'post', novalidate: true },
        el('div', { 'data-form-message': true, role: 'alert' }),
        el('div', { class: 'field' },
            el('label', { for: 'relogin-username' }, 'Felhasználónév'),
            el('input', { id: 'relogin-username', name: 'username', type: 'text', autocomplete: 'username', readonly: true, value: username })),
        el('div', { class: 'field' },
            el('label', { for: 'relogin-password' }, 'Jelszó'),
            el('div', { class: 'input-group' }, password,
                el('button', { type: 'button', class: 'button-secondary', 'data-toggle-password': 'relogin-password' }, 'Mutat')),
            el('p', { class: 'field-error', id: 'relogin-password-error', 'data-error-for': 'password' })),
        el('button', { type: 'submit', class: 'button-main' }, 'Belépés és folytatás'),
        quit);
    const content = [el('p', {}, 'Adja meg újra a jelszavát. A megkezdett művelet onnan folytatódik, ahol abbamaradt.'), form];
    const labels = pendingLabels();
    if (labels.length > 0) {
        content.push(el('p', { class: 'hint' },
            `Ha megszakítja, függőben marad: ${labels.join('; ')}. A következő belépésekor döntenie kell róla.`));
    }
    const { close, closed } = openDialog({
        title: 'A munkamenet lejárt',
        content,
        isDismissible: false,
    });
    enablePasswordToggles(form);
    /** Az utoljára elküldött belépés. */
    let attempt = null;
    /** Egy korábbi belépés munkamenetet hozhatott létre; egy későbbi hibás próbálkozás ezt nem szünteti meg. */
    let mayBeSignedIn = false;
    /** Csak akkor teljesül, ha a kilépés nem sikerült; addig a megszakított művelet nem folytatódhat. */
    let quitting = null;
    quit.addEventListener('click', () => {
        quit.disabled = true;
        quitting = abandon().catch((error) => {
            quitting = null;
            quit.disabled = false;
            showError(form.querySelector('[data-form-message]'), error, error.outcomeUnknown ? { text: LOGOUT_UNKNOWN } : {});
        });
    });

    async function abandon() {
        if (attempt !== null) {
            // A már elküldött belépés a kiszolgálón megtörténhet: a végét megvárva az új munkamenetet is meg kell szüntetni.
            await attempt.catch(() => {});
        }
        if (mayBeSignedIn) {
            await logout();
        }
        await leave(loginPath);
    }

    onSubmit(form, async () => {
        if (quitting !== null) {
            await quitting;
            return;
        }
        FieldErrors.throwIfAny(password.value === '' ? { password: 'Adja meg a jelszavát.' } : {});
        attempt = login(username, password.value).then((data) => {
            mayBeSignedIn = true;
            return data;
        }, (error) => {
            mayBeSignedIn ||= error.outcomeUnknown === true;
            throw error;
        });
        const answer = await attempt;
        password.value = '';
        if (quitting !== null) {
            await quitting;
            return;
        }
        // Közben ideiglenes jelszót kapott: a cseréig semmi más nem hajtható végre.
        if (answer.password_change_required && location.pathname !== passwordPath) {
            await leave(answer.redirect);
        }
        close('signed-in');
    }, {
        onError(error) {
            if (error.code === 'LOGIN_FAILED') {
                password.value = '';
                password.focus();
            }
            return error.code === 'NO_ANSWER' ? { text: 'A kiszolgáló nem válaszolt. A művelet nem veszett el, próbálja újra a belépést.' } : {};
        },
    });
    await closed;
}
