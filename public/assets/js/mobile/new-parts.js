import { el } from '../core/dom.js';
import { facts, startScreen } from './screen.js';
import { placesText } from './stock.js';

const list = el('ul', { class: 'menu-cards' });
const { content } = startScreen({
    load: (get) => get('/api/new-parts'),
    render({ items }) {
        list.replaceChildren(...items.map(row));
        if (items.length === 0) {
            list.append(el('li', { class: 'message' }, 'Nincs standard helyre váró új cikk.'));
        }
    },
});
content.append(list);

function row(item) {
    return el('li', {}, el('a', { class: 'menu-card', href: `/m/new-parts/${item.item_id}` },
        el('strong', {}, item.item_number),
        el('span', {}, item.item_name),
        facts([
            ['Helye', placesText(item.locations).join(', ')],
            ['Méretek', item.dimensions === null ? 'Hiányoznak' : 'Megvannak'],
            ['Tulajdonos', item.owner_name],
        ])));
}
