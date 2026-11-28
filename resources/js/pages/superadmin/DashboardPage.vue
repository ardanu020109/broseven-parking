<script setup>
import AccessProbe from '@/components/AccessProbe.vue';
import { useAuth } from '@/composables/useAuth';
import { useDateFormat } from '@/composables/useDateFormat';

const { user } = useAuth();
const { formatDateTime } = useDateFormat();
</script>

<template>
    <div class="animate-in">
        <div class="page-header">
            <div>
                <h1 class="page-title">Halo, {{ user?.name }}</h1>
                <p class="page-subtitle">Statistik dan grafik dashboard super admin dibuat di Tahap 8.</p>
            </div>
        </div>

        <div class="stack">
            <div class="card">
                <div class="card-header">
                    <h2 class="card-title">Informasi Akun</h2>
                    <span class="badge badge-info">{{ user?.role_label }}</span>
                </div>
                <div class="card-body">
                    <ul style="margin: 0; padding-left: 20px">
                        <li>Email: {{ user?.email }}</li>
                        <li>Status akun: {{ user?.status_label }}</li>
                        <li>Login terakhir: {{ formatDateTime(user?.last_login_at) }}</li>
                    </ul>
                </div>
            </div>

            <AccessProbe />
        </div>
    </div>
</template>
