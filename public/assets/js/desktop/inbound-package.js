import { pieces } from '../core/dom.js';
import { FieldErrors } from '../core/form.js';
import { booking, correctionNotice, lineField, startOffice, textField } from './office.js';

startOffice({
    'line-add': ({ id, name }) => ({
        title: 'Tétel felvétele',
        subject: name,
        text: 'A cikk nem avizált tételként, nulla várt mennyiséggel kerül a kollira.',
        fields: [lineField('item_code', 'Cikkszám vagy vonalkód', { required: 'Adja meg a cikket.' })],
        confirmLabel: 'Felvétel',
        send: (values) => booking(`/api/packages/${id}/lines`, `${values.item_code}, ${name}`, () => values, 'line-added')(values),
        errorFields: { ITEM_NOT_FOUND: 'item_code', ITEM_AMBIGUOUS: 'item_code', ITEM_ON_PACKAGE: 'item_code' },
    }),
    'receipt-correct': ({ id, quantity, item, itemName, location }) => {
        const booked = Number(quantity);
        return {
            title: 'Átvétel javítása',
            subject: `${item}${itemName === '' ? '' : `, ${itemName}`}: könyvelve ${pieces(booked)}, ${location}`,
            text: 'A készlet a különbséggel csökken. Ha a különbség nincs meg szabadon a helyen, készletmozgás nem történik, hanem leltárkérés készül.',
            fields: [
                quantityField(booked),
                textField('reason', 'Javítás indoka', 'Adja meg a javítás indokát.'),
                lineField('count_location', 'Leltározandó hely', { required: 'Adja meg a leltározandó helyet.', revealedBy: 'COUNT_LOCATION_REQUIRED' }),
            ],
            confirmLabel: 'Javítás',
            send: (values) => booking(
                `/api/receipts/${id}/correct`,
                `${item}, ${pieces(booked)} helyett ${pieces(values.quantity)}, ${location}`,
                () => values,
                correctionNotice,
            )(values),
            errorFields: {
                COUNT_LOCATION_REQUIRED: 'count_location', LOCATION_NOT_FOUND: 'count_location', LOCATION_WRONG_TYPE: 'count_location',
                LOCATION_NOT_USABLE: 'count_location', LOCATION_STATUS_NOT_ALLOWED: 'count_location', LOCATION_HAS_OTHER_ITEM: 'count_location',
            },
        };
    },
});

/** A javítás csak csökkenthet; a többletet kiegészítő átvétellel kell könyvelni. */
function quantityField(booked) {
    return {
        ...lineField('quantity', 'Valós darabszám', { attributes: { inputmode: 'numeric', maxlength: '10' } }),
        hint: `0 és ${booked - 1} között. Többletet kiegészítő átvétellel kell könyvelni.`,
        read(input) {
            const text = input.value.trim();
            if (!/^\d+$/.test(text) || Number(text) >= booked) {
                throw new FieldErrors({ quantity: `0 és ${booked - 1} közötti egész számot adjon meg.` });
            }
            return Number(text);
        },
    };
}
