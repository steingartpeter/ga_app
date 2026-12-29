import { loginPath, logout, passwordPath } from './api.js';
import { confirmAction } from './dialog.js';
import { leave, reload } from './dom.js';
import { enablePasswordToggles } from './form.js';
import { showError, showNotice, withNotice } from './message.js';
import { offerPending, pendingLabels } from './pending.js';

export const LOGOUT_UNKNOWN = 'Hiba történt, ezért lehet, hogy még be van jelentkezve. Próbálja újra a kilépést.';

/**
 * Minden oldal közös indítása.
 * @param {{onPendingSettled?: (result: {data?: object, error?: Error}) => void}} options onPendingSettled: egy korábbról
 *     maradt függő művelet eredménye megvan; a képernyő töltse be újra az adatait
 */
export function startPage({ onPendingSettled } = {}) {
    // A böngésző memóriájából visszahozott oldal elavult lehet, vagy már másé a munkamenet.
    addEventListener('pageshow', (event) => {
        if (event.persisted) {
            reload();
        }
    });
    enablePasswordToggles(document);
    // A később megnyíló ablakok kilépés gombja is ide tartozik.
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-logout]');
        if (button !== null) {
            logOut(button);
        }
    });
    document.querySelectorAll('[data-needs-js]').forEach((button) => { button.disabled = false; });
    showNotice();
    // A jelszócsere oldala kimarad: ideiglenes jelszóval más kérés nem hajtható végre.
    if (location.pathname !== passwordPath) {
        offerPending(onPendingSettled);
    }
}

async function logOut(button) {
    const dialog = button.closest('dialog');
    // Ablakból indítva a többi gombja sem használható, különben a kilépés közben új kérés indulhatna.
    const buttons = dialog === null ? [button] : [...dialog.querySelectorAll('button:not(:disabled)')];
    const setDisabled = (isDisabled) => buttons.forEach((each) => { each.disabled = isDisabled; });
    setDisabled(true);
    const labels = pendingLabels();
    if (labels.length > 0 && !await confirmAction({
        title: 'Befejezetlen művelet',
        text: `Függőben marad: ${labels.join('; ')}. A következő belépésekor, ezen az eszközön döntenie kell róla; addig más `
            + 'nem látja. Biztosan kilép?',
        confirmLabel: 'Kilépés',
    })) {
        setDisabled(false);
        return;
    }
    try {
        await logout();
        await leave(withNotice(loginPath, 'logged-out'));
    } catch (error) {
        setDisabled(false);
        showError(dialog?.querySelector('[data-form-message]') ?? document.getElementById('page-message'), error, error.outcomeUnknown ? { text: LOGOUT_UNKNOWN } : {});
    }
}
