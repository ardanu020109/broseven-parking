import axios from 'axios';

const api = axios.create({
    baseURL: '/',
    withCredentials: true,
    withXSRFToken: true,
    headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    },
});

// Endpoint yang menangani kegagalan autentikasinya sendiri.
const SILENT_PATHS = [
    '/api/auth/login',
    '/api/auth/register',
    '/api/auth/logout',
    '/api/auth/user',
];

api.interceptors.response.use(
    (response) => response,
    (error) => {
        const status = error.response?.status;
        const code = String(error.response?.data?.code ?? '');
        const url = error.config?.url ?? '';
        const silent = SILENT_PATHS.some((path) => url.startsWith(path));

        const sessionEnded =
            status === 401 || status === 419 || (status === 403 && code.startsWith('account_'));

        if (sessionEnded && !silent) {
            window.dispatchEvent(new CustomEvent('auth:expired', { detail: { status, code } }));
        }

        return Promise.reject(error);
    }
);

export default api;
