import { el, localTime, pieces } from '../core/dom.js';
import { can, facts, startScreen } from './screen.js';
import { blockedStatus, blockName } from './stock.js';

const list = el('ul', { class: 'menu-cards' });
const { content } = startScreen({
    load: (get) => get('/api/blocks'),
    render({ tasks }) {
        list.replaceChildren(...tasks.map(row));
        if (tasks.length === 0) {
            list.append(el('li', { class: 'message' }, 'Nincs nyitott zárolás vagy feloldás.'));
        }
    },
});
if (can('stock.block')) {
    content.append(el('a', { class: 'button button-main', href: '/m/blocks/new' }, 'Zárolás vagy feloldás'));
}
content.append(list);

function row(task) {
    return el('li', {}, el('a', { class: 'menu-card', href: `/m/blocks/${task.id}` },
        el('strong', {}, `${blockName(task.type)}: ${task.source} → ${task.target}`),
        el('span', {}, `${task.item_number}, ${pieces(task.quantity)}`),
        facts([
            ['Áru állapota', blockedStatus(task)],
            ['Tulajdonos', task.owner_name],
            ['Indította', `${task.started_by}, ${localTime(task.created_at)}`],
        ])));
}
