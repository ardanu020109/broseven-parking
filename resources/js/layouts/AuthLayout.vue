<script setup>
import { Clock, QrCode, ShieldCheck } from 'lucide-vue-next';
import SiteLogo from '@/components/SiteLogo.vue';
import { useSite } from '@/composables/useSite';

const { site } = useSite();

defineProps({
    wide: { type: Boolean, default: false },
});
</script>

<template>
    <div class="auth-shell">
        <aside class="auth-aside">
            <RouterLink to="/" class="auth-brand">
                <SiteLogo />
                {{ site.app_name }}
            </RouterLink>

            <div>
                <h2 class="auth-headline">
                    Smart Parking Management for a <em>Better Experience</em>
                </h2>
                <p class="auth-lead">
                    Kelola parkir lebih mudah, cepat, dan transparan dengan sistem manajemen parkir modern.
                </p>
            </div>

            <ul class="auth-points">
                <li>
                    <span class="point-icon"><QrCode :size="18" /></span>
                    Karcis digital dengan QR Code unik
                </li>
                <li>
                    <span class="point-icon"><Clock :size="18" /></span>
                    Perhitungan biaya parkir otomatis
                </li>
                <li>
                    <span class="point-icon"><ShieldCheck :size="18" /></span>
                    Transaksi tercatat dan aman
                </li>
            </ul>
        </aside>

        <main class="auth-main">
            <div class="auth-card" :class="{ 'auth-card--wide': wide }">
                <RouterLink to="/" class="auth-mobile-brand">
                    <SiteLogo />
                    {{ site.app_name }}
                </RouterLink>
                <slot />
            </div>
        </main>
    </div>
</template>
