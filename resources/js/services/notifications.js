import api from './api';

export async function fetchNotifications() {
    const { data } = await api.get('/api/notifications');

    return data;
}

export async function markNotificationRead(id) {
    const { data } = await api.post(`/api/notifications/${encodeURIComponent(id)}/read`);

    return data;
}

export async function markAllNotificationsRead() {
    const { data } = await api.post('/api/notifications/read-all');

    return data;
}
