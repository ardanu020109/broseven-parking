<script setup>
import DashboardShell from './DashboardShell.vue';
import { employeeMenu } from '@/config/navigation';
</script>

<template>
    <DashboardShell :menu="employeeMenu" summary-url="/api/employee/summary" account-path="/karyawan/akun" />
</template>
