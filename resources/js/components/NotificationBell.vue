<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { Bell, BellOff, CheckCheck } from 'lucide-vue-next';
import {
    fetchNotifications,
    markAllNotificationsRead,
    markNotificationRead,
} from '@/services/notifications';
import { useDateFormat } from '@/composables/useDateFormat';
import { useDismiss } from '@/composables/useDismiss';

const POLL_MS = 60000;

const router = useRouter();
const { formatDateTime } = useDateFormat();

const root = ref(null);
const open = ref(false);
const items = ref([]);
const unread = ref(0);
const loading = ref(false);
const failed = ref(false);

let timer = null;

useDismiss(root, () => (open.value = false));

async function load({ silent = false } = {}) {
    if (!silent) loading.value = true;

    try {
        const data = await fetchNotifications();

        items.value = data.items;
        unread.value = data.unread_count;
        failed.value = false;
    } catch {
        failed.value = true;
    } finally {
        loading.value = false;
    }
}

function toggle() {
    open.value = !open.value;

    if (open.value) {
        load();
    }
}

/** Hanya path internal yang diikuti (cegah open redirect). */
function isInternalPath(url) {
    return typeof url === 'string' && url.startsWith('/') && !url.startsWith('//');
}

async function openItem(item) {
    open.value = false;

    if (!item.read) {
        try {
            const data = await markNotificationRead(item.id);

            unread.value = data.unread_count;
            item.read = true;
        } catch {
            // Gagal menandai dibaca tidak boleh menghalangi navigasi.
        }
    }

    if (isInternalPath(item.url)) {
        router.push(item.url);
    }
}

async function readAll() {
    try {
        const data = await markAllNotificationsRead();

        unread.value = data.unread_count;
        items.value.forEach((item) => (item.read = true));
    } catch {
        failed.value = true;
    }
}

onMounted(() => {
    load({ silent: true });

    timer = setInterval(() => {
        if (!document.hidden) {
            load({ silent: true });
        }
    }, POLL_MS);
});

onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <div ref="root" class="dropdown">
        <button
            type="button"
            class="icon-button"
            aria-label="Notifikasi"
            aria-haspopup="true"
            :aria-expanded="open"
            @click="toggle"
        >
            <Bell :size="19" />
            <span v-if="unread > 0" class="count">{{ unread > 9 ? '9+' : unread }}</span>
        </button>

        <Transition name="pop">
            <div v-if="open" class="dropdown-panel" role="dialog" aria-label="Notifikasi">
                <div class="notif-head">
                    <strong>Notifikasi</strong>
                    <button v-if="unread > 0" type="button" class="btn btn-ghost btn-sm" @click="readAll">
                        <CheckCheck :size="16" /> Tandai semua dibaca
                    </button>
                </div>

                <div v-if="loading && !items.length" class="notif-loading">
                    <span class="skeleton"></span>
                    <span class="skeleton"></span>
                    <span class="skeleton skeleton--short"></span>
                </div>

                <div v-else-if="failed" class="notif-empty">
                    <p>Notifikasi gagal dimuat.</p>
                    <button type="button" class="btn btn-secondary btn-sm" @click="load()">Coba lagi</button>
                </div>

                <div v-else-if="!items.length" class="notif-empty">
                    <span class="empty-state-icon"><BellOff :size="24" /></span>
                    <p>Belum ada notifikasi.</p>
                </div>

                <ul v-else class="notif-list">
                    <li v-for="item in items" :key="item.id">
                        <button
                            type="button"
                            class="notif-item"
                            :class="{ 'is-unread': !item.read }"
                            @click="openItem(item)"
                        >
                            <span class="notif-dot"></span>
                            <span class="notif-text">
                                <strong>{{ item.title }}</strong>
                                <span>{{ item.message }}</span>
                                <small>{{ formatDateTime(item.created_at) }}</small>
                            </span>
                        </button>
                    </li>
                </ul>
            </div>
        </Transition>
    </div>
</template>
