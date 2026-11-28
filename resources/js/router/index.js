import { createRouter, createWebHistory } from 'vue-router';
import { useAuth } from '@/composables/useAuth';

const routes = [
    {
        path: '/',
        name: 'home',
        component: () => import('@/pages/public/HomePage.vue'),
        meta: { title: 'Beranda' },
    },
    {
        path: '/login',
        name: 'login',
        component: () => import('@/pages/auth/LoginPage.vue'),
        meta: { title: 'Login', guestOnly: true },
    },
    {
        path: '/register',
        name: 'register',
        component: () => import('@/pages/auth/RegisterPage.vue'),
        meta: { title: 'Registrasi Karyawan', guestOnly: true },
    },
    {
        path: '/admin/dashboard',
        name: 'admin.dashboard',
        component: () => import('@/pages/superadmin/DashboardPage.vue'),
        meta: { title: 'Dashboard Super Admin', requiresAuth: true, roles: ['super_admin'] },
    },
    {
        path: '/karyawan/dashboard',
        name: 'employee.dashboard',
        component: () => import('@/pages/employee/DashboardPage.vue'),
        meta: { title: 'Dashboard Karyawan', requiresAuth: true, roles: ['employee'] },
    },
    {
        // Halaman pengujian sistem desain. Dihapus pada Tahap 20.
        path: '/design',
        name: 'design',
        component: () => import('@/pages/public/DesignSystemPage.vue'),
        meta: { title: 'Design System' },
    },
    {
        path: '/:pathMatch(.*)*',
        name: 'not-found',
        component: () => import('@/pages/public/NotFoundPage.vue'),
        meta: { title: 'Halaman Tidak Ditemukan' },
    },
];

const router = createRouter({
    history: createWebHistory(),
    routes,
    scrollBehavior() {
        return { top: 0, behavior: 'smooth' };
    },
});

router.beforeEach(async (to) => {
    const auth = useAuth();

    // Muat status login sekali saat aplikasi pertama dibuka.
    await auth.init();

    if (to.meta.requiresAuth && !auth.isAuthenticated.value) {
        return { name: 'login', query: { redirect: to.fullPath } };
    }

    if (to.meta.guestOnly && auth.isAuthenticated.value) {
        return auth.homePath();
    }

    // Role tidak sesuai: arahkan ke halaman utama role-nya sendiri.
    if (to.meta.roles && !to.meta.roles.includes(auth.user.value?.role)) {
        return auth.homePath();
    }

    return true;
});

router.afterEach((to) => {
    const appName = 'BroSeven! Parking';
    document.title = to.meta.title ? `${to.meta.title} | ${appName}` : appName;
});

export default router;
