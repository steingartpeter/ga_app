import { confirmAction } from '../core/dialog.js';
import { el, pieces } from '../core/dom.js';
import { createScanner } from './scan.js';
import { backLink, book, button, clearSaid, facts, noticeStatus, recordId, say, sayError, setTitle, startScreen } from './screen.js';

let shipment = null;
let hasDifference = false;
const { content, refresh } = startScreen({
    async load(get) {
        const [data, differences] = await Promise.all([
            get(`/api/shipments/${recordId}`), get(`/api/shipments/${recordId}/differences`),
        ]);
        return { ...data, differences };
    },
    render,
});
/* Kód itt nem következik: a szkenner az eltévedt beolvasást nyeli el, hogy a záró Enter ne nyomjon gombot. */
const scanner = createScanner(content);
const summary = el('div');
const lists = el('div', { class: 'screen' });
const finishButton = button('', finish, 'button-main');
content.append(backLink(`/m/shipments/${recordId}`, 'Vissza a kollikhoz'), summary, lists, finishButton);

const isReceiving = () => shipment.notices.some(({ status }) => status === 'RECEIVING');

function render(data) {
    shipment = data;
    setTitle(`Átvétel befejezése: ${shipment.shipment_number}`);
    summary.replaceChildren(facts(shipment.notices.map((notice) => [
        notice.owner_name, `${noticeStatus(notice.status)}, ${notice.arrived_count} / ${notice.package_count} kolli`,
    ])));
    const { missing_packages: missing, packages_without_stock: untouched, lines, unknown_goods: unknown } = data.differences;
    const packageRow = (each) => [el('strong', {}, each.package_number), el('span', {}, each.owner_name)];
    const groups = [
        group('Hiányzó kollik', missing, packageRow),
        group('Átvett kollik könyvelés nélkül', untouched, packageRow),
        group('Eltérő tételek', lines, (line) => [
            el('strong', {}, line.item_number), el('span', {}, line.item_name),
            el('span', {}, `Kolli: ${line.package_number}. ${difference(line)}`),
        ]),
        group('Nyitott ismeretlenáru-jelzések', unknown, (goods) => [
            el('strong', {}, pieces(goods.quantity)), el('span', {}, goods.description),
        ]),
    ].filter((each) => each !== null);
    hasDifference = groups.length > 0;
    lists.replaceChildren(...groups);
    if (!hasDifference && isReceiving()) {
        lists.append(el('p', { class: 'message message-success' }, 'Minden egyezik.'));
    }
    finishButton.textContent = hasDifference ? 'Befejezés eltéréssel' : 'Átvétel befejezése';
    finishButton.hidden = !isReceiving();
    if (shipment.notices.every(({ status }) => status === 'ANNOUNCED')) {
        lists.replaceChildren(el('p', { class: 'message' }, 'Ebből a szállítmányból még egyetlen kollit sem vettek át.'));
    }
}

function group(title, rows, content) {
    return rows.length === 0 ? null : el('section', {},
        el('h2', {}, `${title} (${rows.length})`), el('ul', { class: 'entries' }, ...rows.map((row) => el('li', {}, ...content(row)))));
}

function difference(line) {
    return [
        `Várt: ${pieces(line.expected_quantity)}, átvett: ${pieces(line.received_quantity)}`,
        ...(line.damaged_quantity > 0 ? [`sérült: ${pieces(line.damaged_quantity)}`] : []),
        ...(line.on_hold_quantity > 0 ? [`visszatartott: ${pieces(line.on_hold_quantity)}`] : []),
    ].join(', ');
}

async function finish() {
    if (!await confirmAction({
        title: hasDifference ? 'Befejezés eltéréssel' : 'Átvétel befejezése',
        text: `Szállítmány: ${shipment.shipment_number}. Ezután új átvétel nem könyvelhető. Biztosan nem várható több áru?`,
        confirmLabel: 'Befejezés',
    })) {
        return;
    }
    clearSaid();
    try {
        await scanner.run(async () => {
            const { data, prefix } = await book(`/api/shipments/${recordId}/finish`, {}, shipment.shipment_number);
            const statuses = new Map(data?.notices.map(({ id, status }) => [id, status]));
            const { notices } = shipment;
            const isFresh = await refresh();
            // Az eredményt a kiszolgáló a befejezés pillanatában értékelte; eltérhet a korábban látott listától.
            const results = (isFresh ? shipment.notices : notices)
                .map(({ id, owner_name: owner, status }) => `${owner}: ${noticeStatus(statuses.get(id) ?? status)}`);
            say(`${prefix}Az átvétel befejeződött. ${results.join('. ')}.`, { kind: 'success' });
            if (!isFresh) {
                finishButton.hidden = true;
            }
        });
    } catch (error) {
        sayError(error);
        await refresh();
    }
}
