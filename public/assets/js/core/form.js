import { clearMessage, describe, showError } from './message.js';

/**
 * Űrlap elküldése: egyszerre csak egyszer, közben inaktív gombokkal. A dobott hiba a mezőnél vagy az űrlap tetején
 * jelenik meg.
 * @param {(form: HTMLFormElement) => Promise<void>} work
 * @param {{fields?: Object<string, string>, onError?: (error: Error) => (object|void)}} options fields: hibakód → mező;
 *     onError: a showError beállításait adhatja vissza: más szöveget vagy egy gombot
 */
export function onSubmit(form, work, { fields = {}, onError = () => {} } = {}) {
    let isBusy = false;
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (isBusy) {
            return;
        }
        isBusy = true;
        clearErrors(form);
        // Az előző művelet visszajelzése az új mellett már félrevezető lenne.
        clearMessage(document.getElementById('page-message'));
        hidePasswords(form);
        const buttons = [...form.querySelectorAll('button[type="submit"]')];
        buttons.forEach((button) => { button.disabled = true; });
        form.setAttribute('aria-busy', 'true');
        let failure = null;
        try {
            await work(form);
        } catch (error) {
            failure = error;
        }
        isBusy = false;
        buttons.forEach((button) => { button.disabled = false; });
        form.removeAttribute('aria-busy');
        // Csak az újra engedélyezett űrlapon lehet a hibás mezőre állni.
        if (failure !== null) {
            showFailure(form, failure, fields, onError(failure) ?? {});
        }
    });
}

/** Mezőhibák, amelyeket a felület már küldés előtt lát. */
export class FieldErrors extends Error {
    /** @param {Object<string, string>} errors mezőnév → üzenet */
    constructor(errors) {
        super('Hibás mező');
        this.errors = errors;
    }

    static throwIfAny(errors) {
        if (Object.keys(errors).length > 0) {
            throw new FieldErrors(errors);
        }
    }
}

function showFailure(form, error, fields, options) {
    if (error instanceof FieldErrors) {
        Object.entries(error.errors).forEach(([name, text]) => setFieldError(form, name, text));
        focusFirstError(form);
        return;
    }
    const field = error.details?.field ?? fields[error.code];
    if (field !== undefined && setFieldError(form, field, describe(error))) {
        focusFirstError(form);
        return;
    }
    showError(form.querySelector('[data-form-message]'), error, options);
}

/** @returns {boolean} van-e ilyen mező az űrlapon */
export function setFieldError(form, name, text) {
    const place = form.querySelector(`[data-error-for="${CSS.escape(name)}"]`);
    if (place === null) {
        return false;
    }
    place.textContent = text;
    form.querySelectorAll(`[name="${CSS.escape(name)}"]`).forEach((input) => {
        if (text === '') {
            input.removeAttribute('aria-invalid');
        } else {
            input.setAttribute('aria-invalid', 'true');
        }
    });
    return true;
}

export function clearErrors(form) {
    form.querySelectorAll('[data-error-for]').forEach((place) => setFieldError(form, place.dataset.errorFor, ''));
    clearMessage(form.querySelector('[data-form-message]'));
}

function focusFirstError(form) {
    form.querySelector('[aria-invalid="true"]:not(:disabled)')?.focus();
}

/** A jelszó láthatóságát kapcsoló gombok a megadott részben. */
export function enablePasswordToggles(root) {
    root.querySelectorAll('[data-toggle-password]').forEach((button) => {
        const input = root.querySelector(`#${CSS.escape(button.dataset.togglePassword)}`);
        setPasswordVisible(button, input, false);
        button.addEventListener('click', () => setPasswordVisible(button, input, input.type === 'password'));
    });
}

/** Küldéskor a jelszó újra rejtett, így a böngésző sem jegyzi meg sima szövegként. */
function hidePasswords(form) {
    form.querySelectorAll('[data-toggle-password]').forEach((button) => {
        setPasswordVisible(button, form.querySelector(`#${CSS.escape(button.dataset.togglePassword)}`), false);
    });
}

function setPasswordVisible(button, input, isVisible) {
    input.type = isVisible ? 'text' : 'password';
    button.textContent = isVisible ? 'Elrejt' : 'Mutat';
    button.setAttribute('aria-label', isVisible ? 'Elrejt: a jelszó elrejtése' : 'Mutat: a jelszó megjelenítése');
}
