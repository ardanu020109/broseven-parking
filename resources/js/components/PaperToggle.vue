<script setup>
import { onMounted } from 'vue';
import { usePaperWidth } from '@/composables/usePaperWidth';

const { paper, options, setPaper, loadDefault } = usePaperWidth();

onMounted(loadDefault);
</script>

<template>
    <div class="segmented" role="group" aria-label="Lebar kertas thermal">
        <button
            v-for="option in options"
            :key="option"
            type="button"
            :class="{ 'is-active': paper === option }"
            :aria-pressed="paper === option"
            @click="setPaper(option)"
        >
            {{ option }} mm
        </button>
    </div>
</template>
