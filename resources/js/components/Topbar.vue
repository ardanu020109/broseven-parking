<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import { Menu } from 'lucide-vue-next';
import NotificationBell from './NotificationBell.vue';
import UserMenu from './UserMenu.vue';
import { useAuth } from '@/composables/useAuth';
import { useDateFormat } from '@/composables/useDateFormat';

defineProps({
    user: { type: Object, required: true },
    accountPath: { type: String, required: true },
});

defineEmits(['toggle-menu', 'logout']);

const route = useRoute();
const { homePath } = useAuth();
const { formatDateTime } = useDateFormat();

const now = ref(new Date());
let timer = null;

onMounted(() => {
    timer = setInterval(() => (now.value = new Date()), 1000);
});

onBeforeUnmount(() => clearInterval(timer));

const crumbs = computed(() => {
    const home = homePath();
    const list = [{ label: 'Dashboard', to: home }];

    if (route.path !== home) {
        if (route.meta.section) {
            list.push({ label: route.meta.section });
        }

        list.push({ label: route.meta.title ?? '' });
    }

    return list;
});
</script>

<template>
    <header class="topbar">
        <div class="topbar-left">
            <button type="button" class="icon-button menu-toggle" aria-label="Buka menu" @click="$emit('toggle-menu')">
                <Menu :size="20" />
            </button>

            <nav aria-label="Breadcrumb">
                <ol class="breadcrumb">
                    <li
                        v-for="(crumb, index) in crumbs"
                        :key="index"
                        :class="{ 'is-current': index === crumbs.length - 1 }"
                        :aria-current="index === crumbs.length - 1 ? 'page' : undefined"
                    >
                        <RouterLink v-if="crumb.to && index < crumbs.length - 1" :to="crumb.to">
                            {{ crumb.label }}
                        </RouterLink>
                        <span v-else>{{ crumb.label }}</span>
                    </li>
                </ol>
            </nav>
        </div>

        <div class="topbar-right">
            <span class="topbar-clock" title="Waktu Makassar (WITA)">{{ formatDateTime(now) }}</span>
            <NotificationBell />
            <UserMenu :user="user" :account-path="accountPath" @logout="$emit('logout')" />
        </div>
    </header>
</template>
