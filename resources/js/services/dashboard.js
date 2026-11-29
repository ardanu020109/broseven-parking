import api from './api';

/** @param {7|14|30} days */
export async function fetchAdminDashboard(days = 7) {
    const { data } = await api.get('/api/admin/dashboard', { params: { days } });

    return data;
}
