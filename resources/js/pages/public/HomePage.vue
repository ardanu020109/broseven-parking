<script setup>
import { SquareParking } from 'lucide-vue-next';
import { useAuth } from '@/composables/useAuth';

const auth = useAuth();
</script>

<template>
    <main class="container" style="padding: 96px 0; text-align: center">
        <span class="brand-mark" style="margin: 0 auto 20px; width: 56px; height: 56px; border-radius: 16px">
            <SquareParking :size="28" />
        </span>
        <h1 style="font-size: clamp(2rem, 5vw, 3.2rem); margin-bottom: 12px">
            Smart Parking Management for a Better Experience
        </h1>
        <p class="text-muted" style="max-width: 560px; margin: 0 auto 28px">
            Kelola parkir lebih mudah, cepat, dan transparan dengan sistem manajemen parkir modern dari BroSeven! Parking.
        </p>

        <div class="row" style="justify-content: center">
            <template v-if="auth.isAuthenticated.value">
                <RouterLink :to="auth.homePath()" class="btn btn-primary btn-lg">Ke Dashboard</RouterLink>
            </template>
            <template v-else>
                <RouterLink to="/login" class="btn btn-primary btn-lg">Login Karyawan</RouterLink>
                <RouterLink to="/register" class="btn btn-secondary btn-lg">Registrasi Karyawan</RouterLink>
            </template>
        </div>
    </main>
</template>
