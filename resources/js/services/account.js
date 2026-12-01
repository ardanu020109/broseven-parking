import api from './api';

export async function fetchAccount() {
    const { data } = await api.get('/api/account');

    return data.user;
}

export async function updateProfile(payload) {
    const { data } = await api.put('/api/account/profile', payload);

    return data.user;
}

export async function changePassword(payload) {
    const { data } = await api.put('/api/account/password', payload);

    return data;
}

export async function uploadAvatar(file) {
    const form = new FormData();

    form.append('avatar', file);

    const { data } = await api.post('/api/account/avatar', form);

    return data.user;
}

export async function removeAvatar() {
    const { data } = await api.delete('/api/account/avatar');

    return data.user;
}
