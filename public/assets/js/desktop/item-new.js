import { request } from '../core/api.js';
import { leave } from '../core/dom.js';
import { FieldErrors, onSubmit } from '../core/form.js';
import { showMessage, withNotice } from '../core/message.js';
import { startOffice } from './office.js';

startOffice();

const form = document.getElementById('item-form');
/** Annak a cikknek a kulcsa, amelynek a felvétele bizonytalanul végződött. */
let uncertain = null;

// Kezelhető tulajdonos nélkül űrlap sincs.
if (form !== null) {
    onSubmit(form, create, {
        fields: { OWNER_NOT_FOUND: 'owner_id', OWNER_INACTIVE: 'owner_id', ITEM_NUMBER_EXISTS: 'item_number', ITEM_BARCODE_EXISTS: 'barcode' },
        onError: (error) => (error.outcomeUnknown
            ? { text: 'Hiba történt, ezért nem tudni, hogy a cikk létrejött-e. Küldje el újra: ha már létrejött, a rendszer jelzi, hogy a cikkszám foglalt.' }
            : {}),
    });
}

async function create() {
    const item = read();
    const key = JSON.stringify([item.owner_id, item.item_number.toUpperCase()]);
    let created;
    try {
        created = await request('POST', '/api/items', { body: item });
    } catch (error) {
        if (error.outcomeUnknown) {
            uncertain = key;
        } else if (error.code === 'ITEM_NUMBER_EXISTS' && uncertain === key) {
            error.message = 'A cikkszám már foglalt: az előző küldés létrehozta a cikket, vagy közben más vette fel.';
        }
        throw error;
    }
    uncertain = null;
    if (form.dataset.fileId !== undefined) {
        await leave(withNotice(`/inbound/files/${form.dataset.fileId}`, 'canRestart' in form.dataset ? 'item-created-restart' : 'item-created-wait'));
    }
    showMessage(document.getElementById('page-message'), `Felvett cikk: ${created.item_number}, ${created.item_name}.`, { kind: 'success' });
    // A tulajdonos megmarad: rendszerint több cikket vesznek fel egymás után.
    ['item_number', 'name', 'barcode'].forEach((name) => { form.elements[name].value = ''; });
    form.elements.item_number.focus();
}

function read() {
    const text = (name) => form.elements[name].value.trim();
    FieldErrors.throwIfAny({
        ...(text('owner_id') === '' && { owner_id: 'Válasszon tulajdonost.' }),
        ...(text('item_number') === '' && { item_number: 'Adja meg a cikkszámot.' }),
        ...(text('name') === '' && { name: 'Adja meg a megnevezést.' }),
    });
    return {
        owner_id: Number(text('owner_id')),
        item_number: text('item_number'),
        name: text('name'),
        barcode: text('barcode') === '' ? null : text('barcode'),
    };
}
