import api from './api';

/** Lebar kertas bawaan dari database ({ paper_width, paper_options }). */
export async function fetchPrintSettings() {
    const { data } = await api.get('/api/employee/print-settings');

    return data;
}

/** Mencatat satu pencetakan. Mengembalikan { copy } (1 = cetakan pertama, 2 atau lebih = cetak ulang). */
export async function logPrint({ type, id, paper }) {
    const { data } = await api.post('/api/employee/prints', { type, id, paper });

    return data;
}
