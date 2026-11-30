import api from './api';

/** Simulasi biaya. Mengembalikan satu hasil per durasi (menit). */
export async function simulateFee(payload) {
    const { data } = await api.post('/api/employee/fee-simulation', payload);

    return data.results;
}

/** Perkiraan biaya sampai saat ini untuk karcis aktif milik karyawan. */
export async function fetchTicketFee(id) {
    const { data } = await api.get(`/api/employee/tickets/${encodeURIComponent(id)}/fee`);

    return data.fee;
}
