<script setup>
import { computed } from 'vue';
import { CircleCheck, Info, TriangleAlert } from 'lucide-vue-next';

const props = defineProps({
    type: { type: String, default: 'info' },
    title: { type: String, default: '' },
});

const icon = computed(
    () =>
        ({
            success: CircleCheck,
            warning: TriangleAlert,
            danger: TriangleAlert,
            info: Info,
        })[props.type] ?? Info
);
</script>

<template>
    <div class="alert" :class="`alert--${type}`" role="alert">
        <component :is="icon" :size="20" class="alert-icon" />
        <div>
            <p v-if="title" class="alert-title">{{ title }}</p>
            <div class="alert-body"><slot /></div>
        </div>
    </div>
</template>
