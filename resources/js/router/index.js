import { createRouter, createWebHistory } from 'vue-router';
import { useAuth } from '@/composables/useAuth';
import { useSite } from '@/composables/useSite';

/** Halaman yang belum dibangun. Dihapus satu per satu pada tahap masing-masing. */
const comingSoon = (path, name, title, stage, section = null) => ({
    path,
    name,
    component: () => import('@/pages/shared/ComingSoonPage.vue'),
    meta: { title, stage, section },
});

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

    // ---------- Super Admin ----------
    {
        path: '/admin',
        component: () => import('@/layouts/AdminLayout.vue'),
        meta: { requiresAuth: true, roles: ['super_admin'] },
        children: [
            { path: '', redirect: { name: 'admin.dashboard' } },
            {
                path: 'dashboard',
                name: 'admin.dashboard',
                component: () => import('@/pages/superadmin/DashboardPage.vue'),
                meta: { title: 'Dashboard' },
            },
            {
                path: 'pengguna',
                name: 'admin.users',
                component: () => import('@/pages/superadmin/UsersPage.vue'),
                meta: { title: 'Pengguna' },
            },
            {
                path: 'transaksi',
                name: 'admin.transactions',
                component: () => import('@/pages/superadmin/TransactionsPage.vue'),
                meta: { title: 'Transaksi Parkir' },
            },
            {
                path: 'laporan',
                name: 'admin.reports',
                component: () => import('@/pages/superadmin/ReportsPage.vue'),
                meta: { title: 'Laporan' },
            },
            {
                path: 'aktivitas',
                name: 'admin.activity',
                component: () => import('@/pages/superadmin/ActivityPage.vue'),
                meta: { title: 'Aktivitas' },
            },
            {
                path: 'pengaturan-website',
                name: 'admin.website',
                component: () => import('@/pages/superadmin/WebsiteSettingsPage.vue'),
                meta: { title: 'Pengaturan Website', section: 'Pengaturan' },
            },
            {
                path: 'akun',
                name: 'admin.account',
                component: () => import('@/pages/shared/AccountPage.vue'),
                meta: { title: 'Akun Saya', section: 'Pengaturan' },
            },
        ],
    },

    // ---------- Karyawan ----------
    {
        path: '/karyawan',
        component: () => import('@/layouts/EmployeeLayout.vue'),
        meta: { requiresAuth: true, roles: ['employee'] },
        children: [
            { path: '', redirect: { name: 'employee.dashboard' } },
            {
                path: 'dashboard',
                name: 'employee.dashboard',
                component: () => import('@/pages/employee/DashboardPage.vue'),
                meta: { title: 'Dashboard' },
            },
            {
                path: 'kendaraan-masuk',
                name: 'employee.entry',
                component: () => import('@/pages/employee/EntryPage.vue'),
                meta: { title: 'Kendaraan Masuk' },
            },
            {
                path: 'karcis',
                name: 'employee.tickets',
                component: () => import('@/pages/employee/TicketsPage.vue'),
                meta: { title: 'Karcis Aktif' },
            },
            {
                path: 'validasi-qr',
                name: 'employee.validate',
                component: () => import('@/pages/employee/ValidateQrPage.vue'),
                meta: { title: 'Validasi QR Code' },
            },
            {
                path: 'kendaraan-keluar',
                name: 'employee.exit',
                component: () => import('@/pages/employee/ExitPage.vue'),
                meta: { title: 'Kendaraan Keluar' },
            },
            {
                path: 'pembayaran/:id(\\d+)',
                name: 'employee.payment',
                component: () => import('@/pages/employee/PaymentDetailPage.vue'),
                meta: { title: 'Detail Pembayaran', section: 'Pembayaran' },
            },
            {
                path: 'riwayat',
                name: 'employee.history',
                component: () => import('@/pages/employee/HistoryPage.vue'),
                meta: { title: 'Riwayat Parkir' },
            },
            {
                path: 'tarif',
                name: 'employee.rates',
                component: () => import('@/pages/employee/RatesPage.vue'),
                meta: { title: 'Tarif Parkir', section: 'Pengaturan' },
            },
            {
                path: 'format-karcis',
                name: 'employee.ticket-format',
                component: () => import('@/pages/employee/TicketFormatPage.vue'),
                meta: { title: 'Format Karcis', section: 'Pengaturan' },
            },
            {
                path: 'akun',
                name: 'employee.account',
                component: () => import('@/pages/shared/AccountPage.vue'),
                meta: { title: 'Akun Saya', section: 'Pengaturan' },
            },
        ],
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
    scrollBehavior(to) {
        if (to.hash) {
            return { el: to.hash, top: 84, behavior: 'smooth' };
        }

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

    // Password sementara dari reset admin: wajib diganti dulu sebelum memakai fitur lain.
    if (auth.user.value?.must_change_password && !['employee.account', 'admin.account'].includes(to.name)) {
        return { name: auth.user.value.role === 'super_admin' ? 'admin.account' : 'employee.account', query: { wajib: '1' } };
    }

    // Role tidak sesuai: arahkan ke halaman utama role-nya sendiri.
    if (to.meta.roles && !to.meta.roles.includes(auth.user.value?.role)) {
        return auth.homePath();
    }

    return true;
});

router.afterEach((to) => {
    const appName = useSite().site.app_name;

    document.title = to.meta.title ? `${to.meta.title} | ${appName}` : appName;
});

export default router;
