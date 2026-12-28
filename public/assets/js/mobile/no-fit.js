import { el, localTime, pieces } from '../core/dom.js';
import { facts, startScreen } from './screen.js';

const list = el('ul', { class: 'menu-cards' });
const { content } = startScreen({
    load: (get) => get('/api/no-fit-reports'),
    render({ reports }) {
        list.replaceChildren(...reports.map(row));
        if (reports.length === 0) {
            list.append(el('li', { class: 'message' }, 'Nincs nyitott jelzés.'));
        }
    },
});
content.append(list);

function row(report) {
    return el('li', {}, el('a', { class: 'menu-card', href: `/m/no-fit/${report.id}` },
        el('strong', {}, report.item_number),
        el('span', {}, `${pieces(report.quantity)} vár a(z) ${report.package_number} kolliban`),
        facts([
            ['Standard hely', report.standard_location],
            ['Tulajdonos', report.owner_name],
            ['Jelezte', report.reported_by],
            ['Időpont', localTime(report.reported_at)],
        ])));
}
