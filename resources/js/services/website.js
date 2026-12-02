import api from './api';

/** Data beranda publik: { site, content, rates }. Tidak butuh login. */
export async function fetchPublicHome() {
    const { data } = await api.get('/api/public/home');

    return data;
}

export async function fetchWebsiteSettings() {
    const { data } = await api.get('/api/admin/website-settings');

    return data;
}

export async function saveWebsiteSettings(payload) {
    const { data } = await api.put('/api/admin/website-settings', payload);

    return data;
}

/** @param {'logo'|'favicon'} kind */
export async function uploadWebsiteImage(kind, file) {
    const form = new FormData();

    form.append('image', file);

    const { data } = await api.post(`/api/admin/website-settings/images/${encodeURIComponent(kind)}`, form);

    return data;
}

export async function removeWebsiteImage(kind) {
    const { data } = await api.delete(`/api/admin/website-settings/images/${encodeURIComponent(kind)}`);

    return data;
}
