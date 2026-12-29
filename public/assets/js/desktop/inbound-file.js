import { plainRequest, startOffice, textField } from './office.js';

startOffice({
    'file-restart': ({ id, name }) => ({
        title: 'Fájl újraindítása',
        subject: name,
        text: 'A fájl a következő ütemezett futáskor kerül sorra. A korábbi hibák láthatók maradnak.',
        confirmLabel: 'Újraindítás',
        send: plainRequest(`/api/inbound-files/${id}/restart`, () => ({}), 'file-restarted'),
    }),
    'file-reject': ({ id, name }) => ({
        title: 'Fájl elvetése',
        subject: name,
        text: 'A fájl nem kerül feldolgozásra, avizó nem készül belőle.',
        fields: [textField('reason', 'Indok', 'Adja meg az indokot.')],
        confirmLabel: 'Elvetés',
        isDangerous: true,
        send: plainRequest(`/api/inbound-files/${id}/reject`, (values) => values, 'file-rejected'),
    }),
});
