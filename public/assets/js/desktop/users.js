import { request } from '../core/api.js';
import { guardDialog } from '../core/dialog.js';
import { leave } from '../core/dom.js';
import { clearErrors, onSubmit } from '../core/form.js';
import { startPage } from '../core/page.js';
import { showTemporaryPassword } from './temporary-password.js';
import { readUser, watchRules } from './user-form.js';

startPage();

const dialog = document.getElementById('new-user-dialog');
const form = document.getElementById('new-user-form');

document.getElementById('new-user').addEventListener('click', () => {
    form.reset();
    clearErrors(form);
    dialog.showModal();
});
const cancel = dialog.querySelector('[data-close-dialog]');
cancel.addEventListener('click', () => dialog.close());
// Küldés közben az ablak nem zárható be, különben a válaszban érkező jelszó váratlanul jelenne meg.
const lockDialog = guardDialog(dialog);
const setSending = (isSending) => {
    lockDialog(isSending);
    cancel.disabled = isSending;
};

watchRules(form);
onSubmit(form, async () => {
    const username = form.elements.username.value.trim();
    const user = readUser(form, username === '' ? { username: 'Adja meg a felhasználónevet.' } : {});
    let issued;
    setSending(true);
    try {
        issued = await request('POST', '/api/users', { body: { username, ...user } });
    } finally {
        setSending(false);
    }
    dialog.close();
    await showTemporaryPassword(issued);
    await leave(`/users/${issued.user.id}`);
}, {
    fields: { USERNAME_EXISTS: 'username', USER_ROLES_NOT_ALLOWED: 'roles', USER_NEEDS_OWNER: 'owner_ids' },
    onError: (error) => (error.outcomeUnknown ? {
        text: 'Hiba történt, ezért nem tudni, hogy a felhasználó létrejött-e. Keresse meg a listában; ha ott van, az '
            + 'adatlapján adjon ki új ideiglenes jelszót.',
        action: { label: 'Lista újratöltése', run: () => leave('/users') },
    } : {}),
});
