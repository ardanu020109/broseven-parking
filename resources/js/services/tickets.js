import api from './api';

export async function fetchTicketFormat() {
    const { data } = await api.get('/api/employee/ticket-format');

    return data;
}

export async function updateTicketFormat(payload) {
    const { data } = await api.put('/api/employee/ticket-format', payload);

    return data;
}

/** Karcis aktif milik karyawan yang login. */
export async function fetchActiveTickets({ search = '', page = 1 } = {}) {
    const params = { page };

    if (search) {
        params.search = search;
    }

    const { data } = await api.get('/api/employee/tickets', { params });

    return data;
}

export async function fetchTicket(id) {
    const { data } = await api.get(`/api/employee/tickets/${encodeURIComponent(id)}`);

    return data.ticket;
}
