import { el, localTime, pieces } from '../core/dom.js';
import { can, facts, startScreen } from './screen.js';

const list = el('ul', { class: 'menu-cards' });
const { content } = startScreen({
    load: (get) => get('/api/transfers'),
    render({ transfers }) {
        list.replaceChildren(...transfers.map(row));
        if (transfers.length === 0) {
            list.append(el('li', { class: 'message' }, 'Nincs nyitott áthelyezés.'));
        }
    },
});
if (can('transfer.start')) {
    content.append(el('a', { class: 'button button-main', href: '/m/transfers/new' }, 'Áthelyezés indítása'));
}
content.append(list);

function row(task) {
    return el('li', {}, el('a', { class: 'menu-card', href: `/m/transfers/${task.id}` },
        el('strong', {}, `${task.source} → ${task.target}`),
        el('span', {}, `${task.item_number}, ${pieces(task.quantity)}`),
        facts([
            ['Felvette', task.executor_name ?? 'Még senki'],
            ['Ok', task.no_fit_report_id === null ? null : `Nem fér el a helyén, kolli: ${task.package_number}`],
            ['Tulajdonos', task.owner_name],
            ['Indította', `${task.started_by}, ${localTime(task.created_at)}`],
        ])));
}
