import { confirmAction } from '../core/dialog.js';
import { el, pieces } from '../core/dom.js';
import { createScanner } from './scan.js';
import { backLink, book, button, clearSaid, facts, lineProgress, noticeStatus, recordId, say, sayError, setTitle, startScreen } from './screen.js';

let shipment = null;
let hasDifference = false;
let isWaiting = false;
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
const finishBar = el('div', { class: 'action-bar' }, finishButton);
content.append(backLink(`/m/shipments/${recordId}`, 'Vissza a kollikhoz'), summary, lists, finishBar);

const isReceiving = () => shipment.notices.some(({ status }) => status === 'RECEIVING');

function render(data) {
    shipment = data;
    setTitle(`Átvétel befejezése: ${shipment.shipment_number}`);
    summary.replaceChildren(facts(shipment.notices.map((notice) => [
        notice.owner_name, `${noticeStatus(notice.status)}, ${notice.arrived_count} / ${notice.package_count} kolli`,
    ])));
    const { missing_packages: missing, packages_not_done: waiting, packages_without_stock: untouched, lines, unknown_goods: unknown } = data.differences;
    const packageRow = (each) => [el('strong', {}, each.package_number), el('span', {}, each.owner_name)];
    const groups = [
        group('Hiányzó kollik', missing, packageRow),
        group('Kész kollik betárolt áru nélkül', untouched, packageRow),
        group('Eltérő tételek', lines, (line) => [
            el('strong', {}, line.item_number), el('span', {}, line.item_name),
            el('span', {}, `Kolli: ${line.package_number}. ${difference(line)}`),
        ]),
        group('Nyitott ismeretlenáru-jelzések', unknown, (goods) => [
            el('strong', {}, pieces(goods.quantity)), el('span', {}, goods.description),
        ]),
    ].filter((each) => each !== null);
    hasDifference = groups.length > 0;
    isWaiting = waiting.length > 0;
    lists.replaceChildren(...(isWaiting ? waitingList(waiting) : []), ...groups);
    if (!hasDifference && !isWaiting && isReceiving()) {
        lists.append(el('p', { class: 'message message-success' }, 'Minden egyezik.'));
    }
    finishButton.textContent = hasDifference ? 'Befejezés eltéréssel' : 'Átvétel befejezése';
    finishBar.hidden = !isReceiving() || isWaiting;
    if (shipment.notices.every(({ status }) => status === 'ANNOUNCED')) {
        lists.replaceChildren(el('p', { class: 'message' }, 'Ebből a szállítmányból még egyetlen kollit sem vettek át.'));
    }
}

/** Amíg van kipakolásra váró kolli, az átvétel nem fejezhető be. */
function waitingList(packages) {
    return [
        el('p', { class: 'message message-warning' }, `Még ${packages.length} kolli kipakolásra vár. Az átvétel csak ezek után fejezhető be.`),
        el('ul', { class: 'menu-cards' }, ...packages.map((each) => el('li', {}, el('a', { class: 'menu-card', href: `/m/packages/${each.id}` },
            el('strong', {}, each.package_number), el('span', {}, lineProgress(each)), el('span', {}, each.owner_name))))),
    ];
}

function group(title, rows, content) {
    return rows.length === 0 ? null : el('section', {},
        el('h2', {}, `${title} (${rows.length})`), el('ul', { class: 'entries' }, ...rows.map((row) => el('li', {}, ...content(row)))));
}

function difference(line) {
    return [
        `Várt: ${pieces(line.expected_quantity)}, betárolva: ${pieces(line.received_quantity)}`,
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
                finishBar.hidden = true;
            }
        });
    } catch (error) {
        sayError(error);
        await refresh();
    }
}
