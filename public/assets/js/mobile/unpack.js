import { el, leave } from '../core/dom.js';
import { createScanner, ScanRejected } from './scan.js';
import { button, clearSaid, facts, lineProgress, pageNumber, read, showPager, startScreen } from './screen.js';

const PAGE_SIZE = 50;

const list = el('ul', { class: 'menu-cards' });
const pager = el('nav', { class: 'pager', 'aria-label': 'Lapozás' });
let isReady = false;

const { content } = startScreen({
    load: (get) => get(`/api/packages?${new URLSearchParams({ status: 'ARRIVED', page: pageNumber(), size: PAGE_SIZE })}`),
    render({ packages, page, size, total }) {
        list.replaceChildren(...packages.map(row));
        if (packages.length === 0) {
            list.append(el('li', { class: 'message' }, 'Nincs kipakolásra váró kolli.'));
        }
        showPager(pager, { page, size, total });
        if (!isReady) {
            isReady = true;
            packageField.activate();
        }
    },
});
const scanner = createScanner(content);

const packageField = scanner.codeField({
    id: 'package-number',
    label: 'Kolli beolvasása',
    async onScan(code) {
        clearSaid();
        const { packages, total } = await read(`/api/packages?${new URLSearchParams({ status: 'ARRIVED', number: code, page: 1, size: PAGE_SIZE })}`);
        if (total === 0) {
            throw new ScanRejected(`A(z) ${code} kolli nem vár kipakolásra. Lehet, hogy még nem vették át, vagy már kész.`);
        }
        if (total === 1) {
            await leave(`/m/packages/${packages[0].id}`);
        }
        showChoice(code, packages);
    },
});
const waiting = el('section', { class: 'screen' }, el('h2', {}, 'Kipakolásra vár'), list, pager);

/* Azonos kolliazonosító több szállítmányban */
const choices = el('ul', { class: 'menu-cards' });
const choiceTitle = el('h2', { tabindex: '-1' });
const choice = el('section', { class: 'screen', hidden: true },
    choiceTitle, el('p', {}, 'Több szállítmányban is van ilyen kolli. Válasszon a szállítmány alapján.'), choices,
    button('Másik kolli', () => {
        choice.hidden = true;
        [packageField.element, waiting].forEach((element) => { element.hidden = false; });
        packageField.clear();
        packageField.activate();
    }));
content.append(packageField.element, waiting, choice);

function showChoice(code, packages) {
    choiceTitle.textContent = `Kolli: ${code}`;
    choices.replaceChildren(...packages.map((each) => card(each, `Szállítmány: ${each.shipment_number}`)));
    [packageField.element, waiting].forEach((element) => { element.hidden = true; });
    choice.hidden = false;
    scanner.deactivate();
    choiceTitle.focus();
}

const row = (each) => card(each, each.package_number, ['Szállítmány', each.shipment_number]);

function card(each, title, ...rows) {
    return el('li', {}, el('a', { class: 'menu-card', href: `/m/packages/${each.id}` },
        el('strong', {}, title),
        el('span', {}, lineProgress(each)),
        facts([...rows, ['Zóna', each.zone], ['Tulajdonos', each.owner_name]])));
}
