import { calendarDay, el } from '../core/dom.js';
import { facts, isOpen, noticeStatus, pageNumber, showPager, startScreen } from './screen.js';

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
        showPager(pager, { page, size, total });
    },
});
content.append(form, list, pager);

form.addEventListener('submit', (event) => {
    event.preventDefault();
    const text = search.value.trim();
    history.replaceState(null, '', text === '' ? location.pathname : `?${new URLSearchParams({ q: text })}`);
    refresh();
});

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
