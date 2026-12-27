import { request } from './api.js';
import { leave } from './dom.js';
import { FieldErrors, onSubmit } from './form.js';
import { withNotice } from './message.js';

export function startPasswordChange() {
    const form = document.getElementById('password-form');
    const { current_password: current, new_password: next, new_password_again: again, username } = form.elements;

    onSubmit(form, async () => {
        FieldErrors.throwIfAny(findErrors(form.dataset, username.value, current.value, next.value, again.value));
        const { redirect } = await request('POST', '/api/password', {
            body: { current_password: current.value, new_password: next.value, return_to: form.dataset.returnTo || null },
        });
        await leave(withNotice(redirect, 'password-changed'));
    }, {
        fields: { PASSWORD_INCORRECT: 'current_password', PASSWORD_NOT_ALLOWED: 'new_password' },
        onError: (error) => (error.outcomeUnknown ? {
            text: 'Hiba történt, ezért nem tudni, hogy a jelszó megváltozott-e. Töltse újra az oldalt; ha be kell lépnie, '
                + 'próbálja az új jelszóval, és ha azt nem fogadja el, a régivel.',
        } : {}),
    });
}

/** Gyors visszajelzés; a szabályokat a kiszolgáló tartatja be, a gyakori jelszavak listáját csak ő ismeri. */
function findErrors(limits, username, current, next, again) {
    const errors = {};
    const password = next.normalize('NFC');
    if (current === '') {
        errors.current_password = 'Adja meg a mostani jelszavát.';
    }
    if ([...password].length < Number(limits.minCharacters)) {
        errors.new_password = `Az új jelszó legalább ${limits.minCharacters} karakter legyen.`;
    } else if (new TextEncoder().encode(password).length > Number(limits.maxBytes)) {
        errors.new_password = `Az új jelszó túl hosszú: legfeljebb ${limits.maxBytes} bájt lehet (egy ékezetes betű két bájt).`;
    } else if (password.toLowerCase().includes(username.toLowerCase())) {
        errors.new_password = 'Az új jelszó nem tartalmazhatja a felhasználónevet.';
    } else if (password === current.normalize('NFC')) {
        errors.new_password = 'Az új jelszó nem egyezhet a jelenlegivel.';
    } else if (next !== again) {
        errors.new_password_again = 'A két új jelszó nem egyezik.';
    }
    return errors;
}
