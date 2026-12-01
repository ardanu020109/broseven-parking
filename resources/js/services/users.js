import api from './api';

const base = '/api/admin/users';

/** Parameter kosong dibuang agar URL tetap bersih. */
function clean(params) {
    return Object.fromEntries(
        Object.entries(params).filter(([, value]) => value !== undefined && value !== null && value !== '')
    );
}

export async function fetchUsers(params = {}) {
    const { data } = await api.get(base, { params: clean(params) });

    return data;
}

export async function fetchUser(id) {
    const { data } = await api.get(`${base}/${encodeURIComponent(id)}`);

    return data.user;
}

export async function updateUser(id, payload) {
    const { data } = await api.patch(`${base}/${encodeURIComponent(id)}`, payload);

    return data.user;
}

export async function approveUser(id) {
    const { data } = await api.post(`${base}/${encodeURIComponent(id)}/approve`);

    return data.user;
}

export async function rejectUser(id, reason) {
    const { data } = await api.post(`${base}/${encodeURIComponent(id)}/reject`, { reason: reason || null });

    return data.user;
}

export async function activateUser(id) {
    const { data } = await api.post(`${base}/${encodeURIComponent(id)}/activate`);

    return data.user;
}

export async function deactivateUser(id) {
    const { data } = await api.post(`${base}/${encodeURIComponent(id)}/deactivate`);

    return data.user;
}

export async function setTransactionAccess(id, enabled) {
    const { data } = await api.put(`${base}/${encodeURIComponent(id)}/transaction-access`, { enabled });

    return data.user;
}

/** Mengembalikan { user, temporary_password }. Password hanya tersedia dari respons ini. */
export async function resetUserPassword(id) {
    const { data } = await api.post(`${base}/${encodeURIComponent(id)}/reset-password`);

    return data;
}

export async function fetchActivities(params = {}) {
    const { data } = await api.get('/api/admin/activities', { params: clean(params) });

    return data;
}
