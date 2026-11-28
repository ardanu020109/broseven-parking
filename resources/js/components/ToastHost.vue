<script setup>
import { CircleCheck, Info, TriangleAlert, X } from 'lucide-vue-next';
import { useToast } from '@/composables/useToast';

const { toasts, remove } = useToast();

const icons = {
    success: CircleCheck,
    danger: TriangleAlert,
    info: Info,
};
</script>

<template>
    <TransitionGroup name="toast" tag="div" class="toast-stack" aria-live="polite">
        <div v-for="toast in toasts" :key="toast.id" class="toast" :class="`toast--${toast.type}`" role="status">
            <component :is="icons[toast.type] ?? Info" :size="19" />
            <span class="toast-message">{{ toast.message }}</span>
            <button type="button" class="toast-close" aria-label="Tutup" @click="remove(toast.id)">
                <X :size="16" />
            </button>
        </div>
    </TransitionGroup>
</template>
