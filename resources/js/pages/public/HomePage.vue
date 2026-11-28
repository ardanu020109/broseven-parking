<script setup>
import { onMounted, ref } from 'vue';
import QRCode from 'qrcode';
import { useDateFormat } from '@/composables/useDateFormat';
import { useCurrency } from '@/composables/useCurrency';

const { formatDate, formatDateTime } = useDateFormat();
const { formatRupiah } = useCurrency();

const now = new Date();
const qrImage = ref('');

onMounted(async () => {
    qrImage.value = await QRCode.toDataURL('BROSEVEN-TEST-TOKEN', {
        width: 160,
        margin: 1,
        color: { dark: '#011638', light: '#EFF0F2' },
    });
});
</script>

<template>
    <main style="max-width: 640px; margin: 48px auto; padding: 0 20px">
        <h1 style="color: var(--color-navy)">BroSeven! Parking</h1>
        <p>Tes environment Tahap 2: Vue 3 + Vite berjalan.</p>

        <ul>
            <li>Tanggal: <strong>{{ formatDate(now) }}</strong></li>
            <li>Tanggal dan waktu: <strong>{{ formatDateTime(now) }}</strong></li>
            <li>Mata uang: <strong>{{ formatRupiah(5000) }}</strong>, <strong>{{ formatRupiah(15000) }}</strong></li>
        </ul>

        <img v-if="qrImage" :src="qrImage" alt="QR Test" width="160" height="160" />

        <p style="margin-top: 24px">
            <RouterLink to="/halaman-tidak-ada">Tes halaman 404</RouterLink>
        </p>
    </main>
</template>
