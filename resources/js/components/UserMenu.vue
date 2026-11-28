<script setup>
import { ref } from 'vue';
import { ChevronDown, LogOut, Settings } from 'lucide-vue-next';
import UserAvatar from './UserAvatar.vue';
import { useDismiss } from '@/composables/useDismiss';

defineProps({
    user: { type: Object, required: true },
    accountPath: { type: String, required: true },
});

const emit = defineEmits(['logout']);

const root = ref(null);
const open = ref(false);

useDismiss(root, () => (open.value = false));

function logout() {
    open.value = false;
    emit('logout');
}
</script>

<template>
    <div ref="root" class="dropdown">
        <button
            type="button"
            class="user-trigger"
            aria-haspopup="menu"
            :aria-expanded="open"
            @click="open = !open"
        >
            <UserAvatar :user="user" />
            <span class="user-trigger-text">
                <strong>{{ user.name }}</strong>
                <small>{{ user.role_label }}</small>
            </span>
            <ChevronDown :size="16" />
        </button>

        <Transition name="pop">
            <div v-if="open" class="dropdown-panel dropdown-panel--menu" role="menu">
                <div class="dropdown-head">
                    <strong>{{ user.name }}</strong>
                    <span>{{ user.email }}</span>
                </div>

                <RouterLink :to="accountPath" class="dropdown-item" role="menuitem" @click="open = false">
                    <Settings :size="17" /> Pengaturan Akun
                </RouterLink>

                <button type="button" class="dropdown-item dropdown-item--danger" role="menuitem" @click="logout">
                    <LogOut :size="17" /> Logout
                </button>
            </div>
        </Transition>
    </div>
</template>
