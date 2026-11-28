<script setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { Wrench } from 'lucide-vue-next';

const route = useRoute();

const title = computed(() => route.meta.title ?? 'Halaman');
const stage = computed(() => route.meta.stage);
</script>

<template>
    <div class="animate-in">
        <div class="page-header">
            <div>
                <h1 class="page-title">{{ title }}</h1>
                <p class="page-subtitle">Halaman ini sedang disiapkan.</p>
            </div>
        </div>

        <div class="card">
            <div class="empty-state">
                <span class="empty-state-icon"><Wrench :size="28" /></span>
                <h2 class="empty-state-title">Segera hadir</h2>
                <p class="empty-state-text">
                    Fitur ini dibangun pada Tahap {{ stage }} pengembangan BroSeven! Parking.
                </p>
            </div>
        </div>
    </div>
</template>
