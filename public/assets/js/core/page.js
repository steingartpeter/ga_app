import { loginPath, logout } from './api.js';
import { leave, reload } from './dom.js';
import { enablePasswordToggles } from './form.js';
import { showError, showNotice, withNotice } from './message.js';

export const LOGOUT_UNKNOWN = 'Hiba történt, ezért lehet, hogy még be van jelentkezve. Próbálja újra a kilépést.';

/** Minden oldal közös indítása. */
export function startPage() {
    // A böngésző memóriájából visszahozott oldal elavult lehet, vagy már másé a munkamenet.
    addEventListener('pageshow', (event) => {
        if (event.persisted) {
            reload();
        }
    });
    enablePasswordToggles(document);
    document.querySelectorAll('[data-logout]').forEach((button) => button.addEventListener('click', () => logOut(button)));
    document.querySelectorAll('[data-needs-js]').forEach((button) => { button.disabled = false; });
    showNotice();
}

async function logOut(button) {
    button.disabled = true;
    try {
        await logout();
        await leave(withNotice(loginPath, 'logged-out'));
    } catch (error) {
        button.disabled = false;
        showError(document.getElementById('page-message'), error, error.outcomeUnknown ? { text: LOGOUT_UNKNOWN } : {});
    }
}
