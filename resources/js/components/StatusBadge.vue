<script setup>
import { computed } from 'vue';

const MAPS = {
    user: {
        active: ['Aktif', 'badge-success'],
        pending: ['Menunggu', 'badge-warning'],
        rejected: ['Ditolak', 'badge-danger'],
        inactive: ['Nonaktif', 'badge-neutral'],
    },
    ticket: {
        active: ['Aktif', 'badge-info'],
        completed: ['Selesai', 'badge-success'],
        cancelled: ['Dibatalkan', 'badge-danger'],
    },
    payment: {
        unpaid: ['Belum Dibayar', 'badge-warning'],
        paid: ['Lunas', 'badge-success'],
        cancelled: ['Dibatalkan', 'badge-danger'],
    },
};

const props = defineProps({
    type: { type: String, required: true },
    value: { type: String, default: '' },
});

const entry = computed(() => MAPS[props.type]?.[props.value] ?? [props.value || '-', 'badge-neutral']);
</script>

<template>
    <span class="badge" :class="entry[1]">{{ entry[0] }}</span>
</template>
