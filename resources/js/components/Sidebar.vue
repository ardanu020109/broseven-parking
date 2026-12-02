<script setup>
import { LogOut } from 'lucide-vue-next';
import SiteLogo from './SiteLogo.vue';
import { useSite } from '@/composables/useSite';
import UserAvatar from './UserAvatar.vue';

defineProps({
    menu: { type: Array, required: true },
    badges: { type: Object, default: () => ({}) },
    open: { type: Boolean, default: false },
    user: { type: Object, required: true },
    home: { type: String, default: '/' },
});

defineEmits(['close', 'logout']);

const { site } = useSite();
</script>

<template>
    <aside class="sidebar" :class="{ 'is-open': open }" aria-label="Menu utama">
        <RouterLink :to="home" class="sidebar-brand" @click="$emit('close')">
            <SiteLogo />
            <span class="brand-name">{{ site.app_name }}</span>
        </RouterLink>

        <nav class="sidebar-nav">
            <template v-for="section in menu" :key="section.label">
                <div class="sidebar-section">{{ section.label }}</div>

                <RouterLink
                    v-for="item in section.items"
                    :key="item.to"
                    :to="item.to"
                    class="nav-item"
                    active-class="is-active"
                    exact-active-class="is-active"
                    @click="$emit('close')"
                >
                    <component :is="item.icon" :size="19" />
                    <span>{{ item.label }}</span>
                    <span v-if="item.badge && badges[item.badge] > 0" class="nav-badge">
                        {{ badges[item.badge] }}
                    </span>
                </RouterLink>
            </template>
        </nav>

        <div class="sidebar-footer">
            <div class="sidebar-user">
                <UserAvatar :user="user" />
                <div class="sidebar-user-info">
                    <div class="sidebar-user-name">{{ user.name }}</div>
                    <div class="sidebar-user-role">{{ user.role_label }}</div>
                </div>
                <button type="button" class="sidebar-logout" aria-label="Logout" title="Logout" @click="$emit('logout')">
                    <LogOut :size="18" />
                </button>
            </div>
        </div>
    </aside>
</template>
