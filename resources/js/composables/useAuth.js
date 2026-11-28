import { computed, reactive } from 'vue';
import api from '@/services/api';

const HOME_PATHS = {
    super_admin: '/admin/dashboard',
    employee: '/karyawan/dashboard',
};

const state = reactive({
    user: null,
    ready: false,
});

let initPromise = null;

async function fetchUser() {
    try {
        const { data } = await api.get('/api/auth/user');
        state.user = data.user ?? null;
    } catch {
        state.user = null;
    } finally {
        state.ready = true;
    }
}

export function useAuth() {
    const user = computed(() => state.user);
    const ready = computed(() => state.ready);
    const isAuthenticated = computed(() => state.user !== null);
    const isSuperAdmin = computed(() => state.user?.role === 'super_admin');
    const isEmployee = computed(() => state.user?.role === 'employee');

    /** Memuat pengguna saat aplikasi pertama dibuka (hanya sekali). */
    function init() {
        if (!initPromise) {
            initPromise = fetchUser();
        }

        return initPromise;
    }

    /** Muat ulang data pengguna dari server. */
    async function refresh() {
        await fetchUser();
    }

    /** Halaman utama sesuai role pengguna. */
    function homePath(target = state.user) {
        return (target && HOME_PATHS[target.role]) || '/';
    }

    async function login(credentials) {
        const { data } = await api.post('/api/auth/login', credentials);

        state.user = data.user;
        state.ready = true;
        initPromise = Promise.resolve();

        return data.user;
    }

    async function register(payload) {
        const { data } = await api.post('/api/auth/register', payload);

        return data;
    }

    /**
     * Logout. Jika server tidak terjangkau (bukan 401/419), error dilempar
     * dan state lokal TIDAK dihapus, karena sesi di server mungkin masih hidup.
     */
    async function logout() {
        try {
            await api.post('/api/auth/logout');
        } catch (error) {
            const status = error.response?.status;

            if (status !== 401 && status !== 419) {
                throw error;
            }
        }

        clear();
    }

    function clear() {
        state.user = null;
    }

    return {
        user,
        ready,
        isAuthenticated,
        isSuperAdmin,
        isEmployee,
        init,
        refresh,
        homePath,
        login,
        register,
        logout,
        clear,
    };
}
