<script setup>
import { onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import Sidebar from '@/components/Sidebar.vue';
import Topbar from '@/components/Topbar.vue';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import api from '@/services/api';
import { useAuth } from '@/composables/useAuth';
import { useToast } from '@/composables/useToast';

const props = defineProps({
    menu: { type: Array, required: true },
    summaryUrl: { type: String, required: true },
    accountPath: { type: String, required: true },
});

const SUMMARY_POLL_MS = 60000;
const DESKTOP_MIN_WIDTH = 1024;

const route = useRoute();
const router = useRouter();
const toast = useToast();
const { user, logout, homePath } = useAuth();

const sidebarOpen = ref(false);
const confirmOpen = ref(false);
const loggingOut = ref(false);
const badges = reactive({});

let summaryTimer = null;

async function loadSummary() {
    try {
        const { data } = await api.get(props.summaryUrl);

        Object.assign(badges, data);
    } catch {
        // Badge hanyalah pelengkap, kegagalannya tidak perlu mengganggu pengguna.
    }
}

async function doLogout() {
    loggingOut.value = true;

    try {
        await logout();
        confirmOpen.value = false;
        await router.replace({ name: 'login' });
    } catch {
        confirmOpen.value = false;
        toast.error('Logout gagal diproses. Periksa koneksi Anda, lalu coba lagi.');
    } finally {
        loggingOut.value = false;
    }
}

function onKeydown(event) {
    if (event.key === 'Escape') {
        sidebarOpen.value = false;
    }
}

function onResize() {
    if (window.innerWidth > DESKTOP_MIN_WIDTH) {
        sidebarOpen.value = false;
    }
}

watch(
    () => route.fullPath,
    () => {
        sidebarOpen.value = false;
        loadSummary();
    }
);

watch(sidebarOpen, (open) => {
    document.body.style.overflow = open ? 'hidden' : '';
});

onMounted(() => {
    loadSummary();

    summaryTimer = setInterval(() => {
        if (!document.hidden) {
            loadSummary();
        }
    }, SUMMARY_POLL_MS);

    window.addEventListener('keydown', onKeydown);
    window.addEventListener('resize', onResize);
    // Dipicu halaman lain (misalnya setelah karcis terbit) agar badge langsung diperbarui.
    window.addEventListener('summary:refresh', loadSummary);
});

onBeforeUnmount(() => {
    clearInterval(summaryTimer);
    window.removeEventListener('keydown', onKeydown);
    window.removeEventListener('resize', onResize);
    window.removeEventListener('summary:refresh', loadSummary);
    document.body.style.overflow = '';
});
</script>

<template>
    <div v-if="user" class="app-shell">
        <Sidebar
            :menu="menu"
            :badges="badges"
            :open="sidebarOpen"
            :user="user"
            :home="homePath()"
            @close="sidebarOpen = false"
            @logout="confirmOpen = true"
        />

        <div class="sidebar-backdrop" :class="{ 'is-visible': sidebarOpen }" @click="sidebarOpen = false"></div>

        <div class="app-main">
            <Topbar
                :user="user"
                :account-path="accountPath"
                @toggle-menu="sidebarOpen = !sidebarOpen"
                @logout="confirmOpen = true"
            />

            <main class="page-content">
                <RouterView v-slot="{ Component, route: current }">
                    <Transition name="page" mode="out-in">
                        <component :is="Component" :key="current.path" />
                    </Transition>
                </RouterView>
            </main>
        </div>

        <ConfirmDialog
            v-model="confirmOpen"
            title="Keluar dari akun?"
            message="Sesi Anda akan diakhiri dan Anda perlu login kembali untuk melanjutkan."
            confirm-text="Ya, Logout"
            :loading="loggingOut"
            @confirm="doLogout"
        />
    </div>
</template>
