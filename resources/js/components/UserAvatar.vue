<script setup>
defineProps({
    user: { type: Object, required: true },
});
</script>

<template>
    <span class="avatar" aria-hidden="true">
        <img v-if="user.avatar_url" :src="user.avatar_url" alt="" />
        <template v-else>{{ user.initials }}</template>
    </span>
</template>
