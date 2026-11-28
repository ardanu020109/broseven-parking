import { createRouter, createWebHistory } from 'vue-router';

const routes = [
    {
        path: '/',
        name: 'home',
        component: () => import('@/pages/public/HomePage.vue'),
        meta: { title: 'Beranda' },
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

router.afterEach((to) => {
    const appName = 'BroSeven! Parking';
    document.title = to.meta.title ? `${to.meta.title} | ${appName}` : appName;
});

export default router;
