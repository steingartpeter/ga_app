import { booking, lineField, startOffice, textField } from './office.js';

const note = () => textField('note', 'Megjegyzés', 'Adja meg a megjegyzést.');
const reason = () => textField('reason', 'Indok', 'Adja meg az indokot.');

startOffice({
    'shipment-not-arrived': ({ id, name }) => ({
        title: 'Meg nem érkezett szállítmány lezárása',
        subject: name,
        text: 'A szállítmány minden avizója teljes hiánnyal zárul, és a tulajdonosok erről visszajelzést kapnak. Később nem nyitható újra.',
        fields: [note()],
        confirmLabel: 'Lezárás',
        isDangerous: true,
        send: booking(`/api/shipments/${id}/close-not-arrived`, name, (values) => values, 'shipment-closed'),
    }),
    'shipment-cancel': ({ id, name }) => ({
        title: 'Szállítmány visszavonása',
        subject: name,
        text: 'Tévesen küldött szállítmányhoz: minden avizója visszavont lesz, áru nem vehető át rá, és visszajelzés nem készül. Később nem állítható vissza.',
        fields: [reason()],
        confirmLabel: 'Visszavonás',
        isDangerous: true,
        send: booking(`/api/shipments/${id}/cancel`, name, (values) => values, 'shipment-cancelled'),
    }),
    'notice-close': ({ id, name }) => ({
        title: 'Eltérés lezárása',
        subject: name,
        text: 'Az eltéréseket tudomásul veszi, az avizó lezárul, és a tulajdonos a tényleges mennyiségekről kap visszajelzést. Később nem nyitható újra.',
        fields: [note()],
        confirmLabel: 'Eltérés lezárása',
        send: booking(`/api/notices/${id}/close`, name, (values) => values, 'notice-closed'),
    }),
    'notice-reopen': ({ id, name }) => ({
        title: 'Visszaadás átvételre',
        subject: name,
        text: 'Az átvétel újra folytatható: a hiányzó kollik átvehetők, a kész kollik kipakolása folytatható. A végén az átvételt újra be kell fejezni.',
        confirmLabel: 'Visszaadás átvételre',
        send: booking(`/api/notices/${id}/reopen`, name, undefined, 'notice-reopened'),
    }),
    'notice-cancel': ({ id, name }) => ({
        title: 'Kézi avizó megszüntetése',
        subject: name,
        text: 'Az avizó visszavont lesz, áru nem vehető át rá. Később nem állítható vissza.',
        fields: [reason()],
        confirmLabel: 'Megszüntetés',
        isDangerous: true,
        send: booking(`/api/notices/${id}/cancel`, name, (values) => values, 'notice-cancelled'),
    }),
    'goods-resolve': ({ id, name }) => ({
        title: 'Ismeretlen áru jelzésének lezárása',
        subject: name,
        text: 'Írja le, mi lett az áruval: például a cikk felvétele után átvették, vagy a fuvarozó visszavitte. A jelzés nem nyitható újra.',
        fields: [note()],
        confirmLabel: 'Jelzés lezárása',
        send: booking(`/api/unknown-goods/${id}/resolve`, name, (values) => values, 'goods-resolved'),
    }),
    'package-add': ({ id, name }) => ({
        title: 'Kolli felvétele',
        subject: name,
        text: 'A listán nem szereplő kolli az avizóra kerül, nulla várt mennyiségű tételekkel. Később nem módosítható.',
        fields: [
            lineField('package_number', 'Kolliazonosító', { required: 'Adja meg a kolliazonosítót.' }),
            itemCodes(),
            lineField('invoice_number', 'Számlaszám (elhagyható)'),
        ],
        confirmLabel: 'Felvétel',
        send: (values) => booking(`/api/notices/${id}/packages`, `${values.package_number}, ${name}`, () => values, 'package-added')(values),
        errorFields: { PACKAGE_EXISTS: 'package_number', ITEM_NOT_FOUND: 'item_codes', ITEM_AMBIGUOUS: 'item_codes', ITEM_ON_PACKAGE: 'item_codes', INVOICE_EXISTS: 'invoice_number' },
    }),
});

/** Cikkszámok vagy vonalkódok soronként; üresen a kolli tétel nélkül kerül fel. */
function itemCodes() {
    const field = textField('item_codes', 'Cikkek (elhagyható)', '');
    field.input.removeAttribute('maxlength');
    return {
        ...field,
        hint: 'Soronként egy cikkszám vagy vonalkód.',
        read: (input) => input.value.split('\n').map((line) => line.trim()).filter((line) => line !== ''),
    };
}
