import { request } from '../core/api.js';
import { confirmAction } from '../core/dialog.js';
import { leave } from '../core/dom.js';
import { clearErrors, onSubmit } from '../core/form.js';
import { clearMessage, showError, showMessage, withNotice } from '../core/message.js';
import { startPage } from '../core/page.js';
import { showTemporaryPassword } from './temporary-password.js';
import { readUser, watchRules } from './user-form.js';

startPage();

const form = document.getElementById('user-form');
const url = `/api/users/${form.dataset.id}`;
const version = Number(form.dataset.version);
const isOwn = 'own' in form.dataset;
const person = `${form.dataset.name} (${form.dataset.username})`;

/* Módosítás után az oldal újratöltődik: az állapotot és az új változatszámot mindig a kiszolgáló adja. */
const reload = (notice) => leave(notice === undefined ? location.pathname : withNotice(location.pathname, notice));

watchRules(form);
onSubmit(form, async () => {
    const user = readUser(form);
    if (hasChanged('input[type="checkbox"]') && !await confirmAction({
        title: 'Jogosultságok módosítása',
        text: isOwn
            ? 'A saját tulajdonosait módosítja. A mentés után a rendszer Önt minden eszközén kilépteti. Folytatja?'
            : `${person} szerepkörei vagy tulajdonosai megváltoznak. A mentés után a rendszer minden eszközén kilépteti. Folytatja?`,
        confirmLabel: 'Mentés és kiléptetés',
    })) {
        return;
    }
    await request('PUT', url, { body: { version, ...user } });
    await reload('user-saved');
}, {
    fields: { USER_ROLES_NOT_ALLOWED: 'roles', USER_NEEDS_OWNER: 'owner_ids' },
    onError: recovery,
});

const ACTIONS = {
    unlock: {
        path: 'unlock',
        done: () => reload('user-unlocked'),
    },
    'temporary-password': {
        path: 'temporary-password',
        confirm: {
            title: 'Ideiglenes jelszó kiadása',
            text: `${person} mostani jelszava azonnal érvényét veszti, és a felhasználó minden eszközén kilép. Folytatja?`,
            confirmLabel: 'Új jelszó kiadása',
        },
        async done(issued) {
            await showTemporaryPassword(issued);
            await reload();
        },
    },
    deactivate: {
        path: 'deactivate',
        confirm: {
            title: 'Felhasználó inaktiválása',
            text: `${person} azonnal kilép minden eszközén, és nem tud újra belépni. A fiók később visszaállítható. Folytatja?`,
            confirmLabel: 'Inaktiválás',
            isDangerous: true,
        },
        done: () => reload('user-deactivated'),
    },
    reactivate: {
        path: 'reactivate',
        confirm: {
            title: 'Felhasználó visszaállítása',
            text: `${person} a korábbi jelszavával és jogaival újra beléphet. Folytatja?`,
            confirmLabel: 'Visszaállítás',
        },
        done: () => reload('user-reactivated'),
    },
};

const actionMessage = document.querySelector('[data-actions-message]');
const actionButtons = [...document.querySelectorAll('[data-action]')];
actionButtons.forEach((button) => button.addEventListener('click', () => run(ACTIONS[button.dataset.action])));

async function run(action) {
    // Sikeres művelet után az oldal újratöltődik, a nem mentett módosítás pedig elveszne.
    if (hasChanged('input')) {
        showMessage(actionMessage, 'Az adatlapon nem mentett módosítás van. Előbb mentse vagy vesse el, utána indítsa a műveletet.', {
            kind: 'error',
            action: {
                label: 'Módosítások elvetése',
                run() {
                    form.reset();
                    clearErrors(form);
                    showMessage(actionMessage, 'A módosításokat elvetette. A művelet most elindítható.');
                },
            },
        });
        return;
    }
    if (action.confirm !== undefined && !await confirmAction(action.confirm)) {
        return;
    }
    clearMessage(actionMessage);
    actionButtons.forEach((button) => { button.disabled = true; });
    try {
        await action.done(await request('POST', `${url}/${action.path}`, { body: action.path === 'unlock' ? {} : { version } }));
    } catch (error) {
        actionButtons.forEach((button) => { button.disabled = false; });
        showError(actionMessage, error, recovery(error));
    }
}

/** Ahol az adatlap elavult vagy az eredmény ismeretlen, ott az újratöltés a teendő. */
function recovery(error) {
    const action = { label: 'Adatlap újratöltése', run: () => reload() };
    if (error.outcomeUnknown) {
        return { text: 'Hiba történt, ezért nem tudni, hogy a művelet végbement-e. Töltse újra az adatlapot, és ellenőrizze az eredményt.', action };
    }
    if (error.code === 'CONCURRENT_CHANGE') {
        return {
            text: 'Az adatlapot közben más is módosította, ezért a változtatását nem mentettük el. Töltse újra az adatlapot, '
                + 'nézze át a friss adatokat, és ismételje meg a módosítást.',
            action,
        };
    }
    return error.code === 'USER_STATUS_NOT_ALLOWED' ? { action } : {};
}

/** Eltér-e valamelyik mező attól, amit a kiszolgáló küldött. */
function hasChanged(selector) {
    return [...form.querySelectorAll(selector)].some((input) => (input.type === 'checkbox'
        ? input.checked !== input.defaultChecked
        : input.value !== input.defaultValue));
}
