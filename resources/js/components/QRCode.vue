<script setup>
import { ref, watch } from 'vue';
import QRCode from 'qrcode';

const props = defineProps({
    value: { type: String, default: '' },
    size: { type: Number, default: 176 },
    margin: { type: Number, default: 1 },
    level: { type: String, default: 'M' },
    dark: { type: String, default: '#000000' },
    light: { type: String, default: '#ffffff' },
    label: { type: String, default: 'QR Code karcis parkir' },
});

const src = ref('');
const failed = ref(false);

let run = 0;

async function render() {
    const id = ++run;

    if (!props.value) {
        src.value = '';
        failed.value = false;
        return;
    }

    try {
        const url = await QRCode.toDataURL(props.value, {
            errorCorrectionLevel: props.level,
            margin: props.margin,
            width: props.size * 2,
            color: { dark: props.dark, light: props.light },
        });

        // Abaikan hasil usang jika nilainya sudah berganti.
        if (id === run) {
            src.value = url;
            failed.value = false;
        }
    } catch {
        if (id === run) {
            src.value = '';
            failed.value = true;
        }
    }
}

watch(() => [props.value, props.size, props.margin, props.level, props.dark, props.light], render, {
    immediate: true,
});
</script>

<template>
    <img
        v-if="src"
        :src="src"
        :alt="label"
        :width="size"
        :height="size"
        class="qr-code"
        draggable="false"
    />
    <div v-else-if="failed" class="qr-fallback" :style="{ width: size + 'px', height: size + 'px' }" role="alert">
        QR Code gagal dibuat
    </div>
    <span v-else class="skeleton qr-skeleton" :style="{ width: size + 'px', height: size + 'px' }"></span>
</template>
