import api from './api';

/** Jenis kendaraan beserta tarif aktifnya, dan lokasi parkir. */
export async function fetchEntryOptions() {
    const { data } = await api.get('/api/employee/entry-options');

    return data;
}

/** Menerbitkan karcis. Mengembalikan data karcis lengkap (termasuk isi QR). */
export async function createEntry(payload) {
    const { data } = await api.post('/api/employee/entries', payload);

    return data.ticket;
}
