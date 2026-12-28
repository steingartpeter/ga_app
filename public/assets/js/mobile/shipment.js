import { confirmAction } from '../core/dialog.js';
import { calendarDay, el, leave } from '../core/dom.js';
import { createScanner, ScanRejected } from './scan.js';
import {
    backLink, book, button, canAuthorize, clearSaid, facts, isOpen, lineProgress, noticeStatus, recordId, say, sayError, setTitle, startScreen,
    TELL_AUTHORIZED,
} from './screen.js';

let shipment = null;
const { content, refresh } = startScreen({
    load: (get) => get(`/api/shipments/${recordId}`),
    render(data) {
        const wasOpen = shipment !== null && hasOpen();
        shipment = data;
        render();
        if (!wasOpen && hasOpen()) {
            nextStep();
        }
    },
});
const scanner = createScanner(content);
const openNotices = () => shipment.notices.filter(({ status }) => isOpen(status));
const hasOpen = () => openNotices().length > 0;
const arrived = () => shipment.packages.filter(({ status }) => status !== 'EXPECTED');

/* Átvételi zóna: a következő kollikra is érvényes, amíg a képernyő nyitva van; egy másik szállítmánynál újra be kell olvasni. */
let zone = null;

const zoneField = scanner.codeField({
    id: 'zone',
    label: 'Átvételi zóna: ide kerülnek a kollik',
    onScan(code) {
        clearSaid();
        zone = code;
        nextStep();
    },
});
const zoneCard = el('div', { class: 'chosen' });

function nextStep() {
    renderSteps();
    (zone === null ? zoneField : packageField).activate();
}

function renderSteps() {
    zoneField.element.hidden = !hasOpen() || zone !== null;
    zoneCard.hidden = !hasOpen() || zone === null;
    packageField.element.hidden = !hasOpen() || zone === null;
    zoneCard.replaceChildren(el('p', {}, 'Átvételi zóna', el('strong', {}, zone ?? '')), button('Másik zóna', () => {
        clearSaid();
        zone = null;
        zoneField.clear();
        nextStep();
    }));
}

/* Kollik beolvasása */
const packageField = scanner.codeField({
    id: 'package-number',
    label: 'Kolli beolvasása',
    async onScan(code) {
        clearSaid();
        const place = zone;
        try {
            const { prefix } = await book(`/api/shipments/${recordId}/arrivals`, { package_number: code, zone: place }, `${code} (${shipment.shipment_number}), zóna: ${place}`);
            const isFresh = await refresh();
            packageField.clear();
            say(`${prefix}A ${code} kolli lerakva: ${place}${isFresh ? ` (${arrived().length} / ${shipment.packages.length})` : ''}.`, { kind: 'success' });
        } catch (error) {
            await refresh();
            if (error.code?.startsWith('LOCATION_') && hasOpen()) {
                zone = null;
                nextStep();
                zoneField.input.value = place;
                zoneField.reject(error);
                return;
            }
            if (error.code !== 'PACKAGE_ALREADY_ARRIVED') {
                throw error;
            }
            packageField.clear();
            say(`A ${code} kollit már átvették.`, { action: openPackage(error.details.package_id, 'Kolli megnyitása') });
        }
    },
    onError(error) {
        if (error.code !== 'PACKAGE_NOT_FOUND') {
            return {};
        }
        return canAuthorize
            ? { action: { label: 'Kolli felvétele', run: () => showAddition(packageField.input.value) } }
            : { text: `${error.message} ${TELL_AUTHORIZED}` };
    },
});
const summary = el('div');
const closedNote = el('p', { class: 'message' }, 'Ennek a szállítmánynak az átvétele befejeződött, új kolli nem vehető át.');
const addButton = button('Kolli felvétele', () => showAddition(''));
const list = el('ul', { class: 'menu-cards' });
const finishLink = el('a', { class: 'button button-main', href: `/m/shipments/${recordId}/finish` }, 'Átvétel befejezése');
const overview = el('section', { class: 'screen' },
    el('nav', { class: 'step-links', 'aria-label': 'Továbblépés' },
        backLink('/m/receiving', 'Szállítmányok'), el('a', { class: 'touch-link', href: '/m/unpack' }, 'Kipakolás ›')),
    closedNote, zoneField.element, zoneCard, packageField.element, finishLink, summary,
    el('h2', {}, 'Kollik'), list, addButton);

function render() {
    setTitle(`Szállítmány: ${shipment.shipment_number}`);
    summary.replaceChildren(facts([
        ['Átvett kollik', `${arrived().length} / ${shipment.packages.length}`],
        ['Rendszám', shipment.vehicle_plate],
        ['Fuvarozó', shipment.carrier_name],
        ['Kezdőnap', shipment.departed_on && calendarDay(shipment.departed_on)],
        ...shipment.notices.map((notice) => [notice.owner_name, noticeStatus(notice.status)]),
    ]));
    closedNote.hidden = hasOpen();
    renderSteps();
    addButton.hidden = !canAuthorize || !hasOpen();
    // Átvett kolli nélkül nincs mit befejezni.
    finishLink.hidden = !shipment.notices.some(({ status }) => status === 'RECEIVING');
    if (!hasOpen()) {
        scanner.deactivate();
        showOverview();
    }
    list.replaceChildren(...shipment.packages.map(row));
    if (shipment.packages.length === 0) {
        list.append(el('li', { class: 'message' }, 'Ezen a szállítmányon még nincs kolli.'));
    }
}

function row(each) {
    const isArrived = each.status !== 'EXPECTED';
    const state = each.status === 'DONE' ? 'Kész' : `Átvett${each.zone === null ? '' : `, zóna: ${each.zone}`}`;
    const progress = isArrived ? `${state}. ${lineProgress(each)}` : 'Várt, még nem olvasták be.';
    const content = [
        el('strong', {}, each.package_number),
        el('span', {}, progress),
        ...(shipment.notices.length > 1 ? [el('span', { class: 'card-owner' }, each.owner_name)] : []),
    ];
    const notice = shipment.notices.find(({ id }) => id === each.notice_id);
    const canUndo = each.status === 'ARRIVED' && !each.has_receipts && !each.has_open_no_fit && notice?.status === 'RECEIVING';
    return el('li', {},
        isArrived
            ? el('a', { class: 'menu-card', href: `/m/packages/${each.id}` }, ...content)
            : el('div', { class: 'menu-card menu-card-idle' }, ...content),
        ...(canUndo ? [undoButton(each)] : []));
}

const openPackage = (id, label) => ({ label, run: () => leave(`/m/packages/${id}`) });

/* Átvétel visszavonása */
function undoButton(each) {
    const element = button('Átvétel visszavonása', () => undo(each));
    element.setAttribute('aria-label', `Átvétel visszavonása: ${each.package_number}`);
    return element;
}

async function undo({ id, package_number: number }) {
    const isLast = arrived().length === 1;
    if (!await confirmAction({
        title: 'Átvétel visszavonása',
        text: `A ${number} kolli újra várt állapotú lesz.${isLast
            ? ' Ez az egyetlen átvett kolli. A visszavonás után a szállítmány újra várt állapotú lehet.' : ''} Visszavonja?`,
        confirmLabel: 'Visszavonás',
    })) {
        return;
    }
    clearSaid();
    try {
        await scanner.run(async () => {
            const { data, prefix } = await book(`/api/packages/${id}/undo-arrival`, {}, `${number} (${shipment.shipment_number})`);
            await refresh();
            const isAnnounced = data?.notices.some(({ status }) => status === 'ANNOUNCED');
            say(`${prefix}A ${number} kolli átvétele visszavonva.${isAnnounced ? ' A szállítmány újra várt állapotú.' : ''}`, { kind: 'success' });
        });
    } catch (error) {
        sayError(error);
        await refresh();
    }
}

/* Kolli felvétele */
const ownerSelect = el('select', { id: 'new-owner' });
ownerSelect.addEventListener('change', () => (newPackage.input.value === '' ? newPackage : newItem).activate());
const newPackage = scanner.codeField({ id: 'new-package', label: 'Kolliazonosító', onScan: () => newItem.activate() });
const invoice = el('input', { id: 'new-invoice', type: 'text', maxlength: '64', autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false' });
let itemCodes = [];
const newItem = scanner.codeField({
    id: 'new-item',
    label: 'Cikk hozzáadása',
    onScan(code) {
        if (itemCodes.includes(code)) {
            throw new ScanRejected('Ez a cikk már szerepel a listán.');
        }
        itemCodes.push(code);
        renderItemCodes();
        newItem.clear();
    },
});
const itemList = el('ul', { class: 'entries' });
const addition = el('section', { class: 'screen', hidden: true },
    el('h2', {}, 'Kolli felvétele'),
    el('div', { class: 'field' }, el('label', { for: 'new-owner' }, 'Tulajdonos'), ownerSelect),
    newPackage.element, newItem.element, itemList,
    el('div', { class: 'field' }, el('label', { for: 'new-invoice' }, 'Számlaszám (elhagyható)'), invoice),
    button('Mégse', () => {
        clearSaid();
        showOverview();
        nextStep();
    }),
    el('div', { class: 'action-bar' }, button('Kolli felvétele', addPackage, 'button-main')));
content.append(overview, addition);

function showAddition(code) {
    clearSaid();
    itemCodes = [];
    renderItemCodes();
    [newPackage, newItem].forEach((field) => field.clear());
    invoice.value = '';
    newPackage.input.value = code;
    const owners = openNotices().map((notice) => el('option', { value: String(notice.id) }, notice.owner_name));
    // Több tulajdonosnál a választás nem lehet véletlen.
    ownerSelect.replaceChildren(...(owners.length > 1 ? [el('option', { value: '' }, 'Válasszon')] : []), ...owners);
    overview.hidden = true;
    addition.hidden = false;
    packageField.clear();
    (code === '' ? newPackage : newItem).activate();
}

function showOverview() {
    addition.hidden = true;
    overview.hidden = false;
}

function renderItemCodes() {
    itemList.replaceChildren(...itemCodes.map((code) => {
        const remove = button('Törlés', () => {
            itemCodes = itemCodes.filter((each) => each !== code);
            renderItemCodes();
            newItem.activate();
        });
        remove.setAttribute('aria-label', `Törlés: ${code}`);
        return el('li', { class: 'entry-row' }, el('span', {}, code), remove);
    }));
}

async function addPackage() {
    clearSaid();
    const number = newPackage.input.value;
    if (ownerSelect.value === '') {
        sayError(new ScanRejected('Válassza ki a kolli tulajdonosát.'));
        ownerSelect.focus();
        return;
    }
    if (number === '') {
        newPackage.reject(new ScanRejected('Adja meg a kolliazonosítót.'));
        return;
    }
    if (newItem.input.value !== '') {
        newItem.reject(new ScanRejected('Ez a cikk még nincs a listán. Entert nyomva vegye fel, vagy törölje a mezőt.'));
        return;
    }
    const noticeId = ownerSelect.value;
    const owner = ownerSelect.selectedOptions[0].text;
    // A felvett kolli nem törölhető, és az áruja a kiválasztott tulajdonos készlete lesz.
    if (ownerSelect.options.length > 1 && !await confirmAction({
        title: 'Kolli felvétele',
        text: `A ${number} kolli tulajdonosa: ${owner}. Később nem módosítható. Felveszi?`,
        confirmLabel: 'Felvétel',
    })) {
        return;
    }
    try {
        await scanner.run(async () => {
            const { prefix } = await book(`/api/notices/${noticeId}/packages`, {
                package_number: number, item_codes: itemCodes, invoice_number: invoice.value.trim() || null,
            }, `${number} (${shipment.shipment_number})`);
            await refresh();
            showOverview();
            nextStep();
            say(`${prefix}A ${number} kolli felkerült a szállítmányra, tulajdonosa: ${owner}. Olvassa be az átvételéhez.`, { kind: 'success' });
        });
    } catch (error) {
        if (error.code === 'PACKAGE_EXISTS') {
            newPackage.reject(error);
        } else {
            sayError(error);
        }
        await refresh();
    }
}
