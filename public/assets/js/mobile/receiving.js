import { calendarDay, el } from '../core/dom.js';
import { facts, isOpen, noticeStatus, startScreen } from './screen.js';

const PAGE_SIZE = 50;

const search = el('input', { id: 'q', name: 'q', type: 'search', autocomplete: 'off', autocapitalize: 'off', spellcheck: 'false', enterkeyhint: 'search' });
const form = el('form', { role: 'search', class: 'form' },
    el('div', { class: 'field' },
        el('label', { for: 'q' }, 'Rendszám vagy szállítmány'),
        el('div', { class: 'input-group' }, search, el('button', { type: 'submit' }, 'Keresés'))));
const list = el('ul', { class: 'menu-cards' });
const pager = el('nav', { class: 'pager', 'aria-label': 'Lapozás' });

/* A szűrő a címben van, így a szállítmányból visszalépve megmarad. */
const filter = () => new URLSearchParams(location.search);
search.value = filter().get('q') ?? '';

const { content, refresh } = startScreen({
    load(get) {
        const query = new URLSearchParams({ status: 'ANNOUNCED,RECEIVING', page: pageNumber(), size: PAGE_SIZE });
        const text = filter().get('q') ?? '';
        if (text !== '') {
            query.set('q', text);
        }
        return get(`/api/shipments?${query}`);
    },
    render: ({ shipments, page, size, total }) => {
        list.replaceChildren(...shipments.map(row));
        if (shipments.length === 0) {
            list.append(el('li', { class: 'message' }, filter().has('q') ? 'Nincs a keresésnek megfelelő várt szállítmány.' : 'Nincs várt szállítmány.'));
        }
        const last = Math.max(1, Math.ceil(total / size));
        pager.hidden = last === 1 && page === 1;
        pager.replaceChildren(
            ...(page > 1 ? [pageLink(Math.min(page - 1, last), 'Előző')] : []),
            el('span', {}, `${page}. oldal, összesen ${last}`),
            ...(page < last ? [pageLink(page + 1, 'Következő')] : []),
        );
    },
});
content.append(form, list, pager);

form.addEventListener('submit', (event) => {
    event.preventDefault();
    const text = search.value.trim();
    history.replaceState(null, '', text === '' ? location.pathname : `?${new URLSearchParams({ q: text })}`);
    refresh();
});

function pageNumber() {
    const page = filter().get('page') ?? '1';
    return /^[1-9]\d{0,5}$/.test(page) ? page : '1';
}

function pageLink(page, label) {
    const query = filter();
    query.set('page', page);
    return el('a', { class: 'button button-secondary', href: `?${query}` }, label);
}

function row(shipment) {
    const open = shipment.notices.filter(({ status }) => isOpen(status));
    const sum = (field) => shipment.notices.reduce((total, notice) => total + notice[field], 0);
    const status = open.some((notice) => notice.status === 'RECEIVING') ? 'RECEIVING' : 'ANNOUNCED';
    return el('li', {}, el('a', { class: 'menu-card', href: `/m/shipments/${shipment.id}` },
        el('strong', {}, shipment.shipment_number),
        el('span', {}, `${noticeStatus(status)}, ${sum('arrived_count')} / ${sum('package_count')} kolli`),
        facts([
            ['Rendszám', shipment.vehicle_plate],
            ['Fuvarozó', shipment.carrier_name],
            ['Kezdőnap', shipment.departed_on && calendarDay(shipment.departed_on)],
            ['Tulajdonos', shipment.notices.map((notice) => notice.owner_name).join(', ')],
        ])));
}
