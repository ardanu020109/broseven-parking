<script setup>
import DashboardShell from './DashboardShell.vue';
import { adminMenu } from '@/config/navigation';
</script>

<template>
    <DashboardShell :menu="adminMenu" summary-url="/api/admin/summary" account-path="/admin/akun" />
</template>
