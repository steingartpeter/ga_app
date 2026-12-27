import { login } from './api.js';
import { leave } from './dom.js';
import { FieldErrors, onSubmit } from './form.js';

export function startLogin() {
    const form = document.getElementById('login-form');
    onSubmit(form, async () => {
        const username = form.elements.username.value.trim();
        const password = form.elements.password.value;
        FieldErrors.throwIfAny({
            ...(username === '' && { username: 'Adja meg a felhasználónevét.' }),
            ...(password === '' && { password: 'Adja meg a jelszavát.' }),
        });
        const { redirect } = await login(username, password, form.dataset.returnTo || null);
        await leave(redirect);
    }, {
        onError(error) {
            if (error.code === 'LOGIN_FAILED') {
                form.elements.password.value = '';
                form.elements.password.focus();
            }
            return error.code === 'NO_ANSWER' ? { text: 'A kiszolgáló nem válaszolt. Ellenőrizze a hálózatot, és próbálja újra.' } : {};
        },
    });
}
