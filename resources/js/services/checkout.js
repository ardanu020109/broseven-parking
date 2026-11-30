import api from './api';

/** Memeriksa karcis dari hasil pindai QR (atau kode yang diketik/ditempel). */
export async function scanTicket(code) {
    const { data } = await api.post('/api/employee/checkout/scan', { code });

    return data;
}

/** Memeriksa karcis yang dipilih dari daftar. */
export async function fetchCheckout(ticketId) {
    const { data } = await api.get(`/api/employee/checkout/tickets/${encodeURIComponent(ticketId)}`);

    return data;
}

/** Membayar dan mengeluarkan kendaraan. Mengembalikan detail pembayaran. */
export async function payTicket(payload) {
    const { data } = await api.post('/api/employee/payments', payload);

    return data.payment;
}

export async function fetchPayment(id) {
    const { data } = await api.get(`/api/employee/payments/${encodeURIComponent(id)}`);

    return data.payment;
}
