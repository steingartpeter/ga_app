import { FieldErrors, setFieldError } from '../core/form.js';

const EXCLUSIVE = 'A tulajdonosi felhasználó szerepkör csak egyedül adható.';
const NEEDS_OWNER = 'Ehhez a szerepkörhöz legalább egy tulajdonost ki kell jelölni.';

/** A szerepkör- és tulajdonosszabályok jelzése már kijelöléskor. */
export function watchRules(form) {
    form.addEventListener('change', (event) => {
        if (event.target.name === 'roles' || event.target.name === 'owner_ids') {
            const errors = ruleErrors(form);
            setFieldError(form, 'roles', errors.roles ?? '');
            setFieldError(form, 'owner_ids', errors.owner_ids ?? '');
        }
    });
}

/**
 * Az űrlap tartalma; hibás kitöltésnél FieldErrors kivétel. A letiltott, saját szerepkörök is benne vannak.
 * @param {Object<string, string>} otherErrors a hívó saját mezőinek hibái, hogy minden hiba egyszerre látszódjon
 */
export function readUser(form, otherErrors = {}) {
    const user = {
        display_name: form.elements.display_name.value.trim(),
        roles: checked(form, 'roles').map((input) => input.value),
        owner_ids: checked(form, 'owner_ids').map((input) => Number(input.value)),
    };
    FieldErrors.throwIfAny({
        ...otherErrors,
        ...(user.display_name === '' && { display_name: 'Adja meg a megjelenített nevet.' }),
        ...(user.roles.length === 0 && { roles: 'Legalább egy szerepkört ki kell jelölni.' }),
        ...ruleErrors(form),
    });
    return user;
}

function ruleErrors(form) {
    const roles = checked(form, 'roles');
    return {
        ...(roles.length > 1 && roles.some((input) => 'exclusive' in input.dataset) && { roles: EXCLUSIVE }),
        ...(roles.some((input) => 'needsOwner' in input.dataset) && checked(form, 'owner_ids').length === 0
            && { owner_ids: NEEDS_OWNER }),
    };
}

function checked(form, name) {
    return [...form.querySelectorAll(`input[name="${name}"]:checked`)];
}
