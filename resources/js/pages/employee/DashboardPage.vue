<script setup>
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { LogOut } from 'lucide-vue-next';
import { useAuth } from '@/composables/useAuth';
import { useDateFormat } from '@/composables/useDateFormat';

const auth = useAuth();
const router = useRouter();
const { formatDateTime } = useDateFormat();
const loggingOut = ref(false);

async function logout() {
    loggingOut.value = true;

    try {
        await auth.logout();
    } finally {
        router.replace({ name: 'login' });
    }
}
</script>

<template>
    <main class="container" style="padding: 48px 0">
        <div class="card">
            <div class="card-header">
                <h1 class="card-title">Dashboard Karyawan (sementara)</h1>
                <span class="badge badge-success">{{ auth.user.value.role_label }}</span>
            </div>
            <div class="card-body">
                <p>Halo, <strong>{{ auth.user.value.name }}</strong>.</p>
                <ul>
                    <li>Email: {{ auth.user.value.email }}</li>
                    <li>Status akun: {{ auth.user.value.status_label }}</li>
                    <li>Login terakhir: {{ formatDateTime(auth.user.value.last_login_at) }}</li>
                </ul>
                <p class="text-muted">Dashboard sebenarnya dibuat di Tahap 9.</p>
                <button class="btn btn-secondary" :class="{ 'is-loading': loggingOut }" @click="logout">
                    <LogOut :size="18" /> Logout
                </button>
            </div>
        </div>
    </main>
</template>
