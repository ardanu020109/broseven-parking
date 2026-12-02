<script setup>
import { ref, watch } from 'vue';
import { SquareParking } from 'lucide-vue-next';
import { useSite } from '@/composables/useSite';

const props = defineProps({
    size: { type: Number, default: 36 },
});

const { site } = useSite();

// Jika gambar logo gagal dimuat, kembali ke ikon bawaan.
const broken = ref(false);

watch(
    () => site.logo_url,
    () => {
        broken.value = false;
    }
);
</script>

<template>
    <img
        v-if="site.logo_url && !broken"
        :src="site.logo_url"
        :alt="site.app_name"
        class="brand-logo"
        :style="{ width: `${props.size}px`, height: `${props.size}px` }"
        @error="broken = true"
    />
    <span v-else class="brand-mark" :style="{ width: `${props.size}px`, height: `${props.size}px` }" aria-hidden="true">
        <SquareParking :size="Math.round(props.size * 0.55)" />
    </span>
</template>
