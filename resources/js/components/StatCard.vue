<script setup>
import { RouterLink } from 'vue-router';

defineProps({
    label: { type: String, required: true },
    value: { type: [String, Number], default: '' },
    note: { type: String, default: '' },
    icon: { type: [Object, Function], default: null },
    tone: { type: String, default: 'blue' },
    to: { type: String, default: '' },
    highlight: { type: Boolean, default: false },
    loading: { type: Boolean, default: false },
});
</script>

<template>
    <component
        :is="to ? RouterLink : 'div'"
        v-bind="to ? { to } : {}"
        class="card card-hover stat-card"
        :class="{ 'stat-card--link': to, 'stat-card--highlight': highlight }"
    >
        <span class="stat-icon" :class="`stat-icon--${tone}`">
            <component :is="icon" v-if="icon" :size="22" />
        </span>

        <div class="stat-card-body">
            <p class="stat-label">{{ label }}</p>

            <template v-if="loading">
                <span class="skeleton stat-skeleton"></span>
                <span class="skeleton skeleton--short stat-skeleton-note"></span>
            </template>

            <template v-else>
                <p class="stat-value">{{ value }}</p>
                <p v-if="note" class="stat-note">{{ note }}</p>
            </template>
        </div>
    </component>
</template>
