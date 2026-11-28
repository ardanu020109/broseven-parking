<script setup>
import { ref } from 'vue';
import api from '@/services/api';

const targets = [
    { label: 'GET /api/admin/summary (khusus super admin)', url: '/api/admin/summary' },
    { label: 'GET /api/employee/summary (khusus karyawan)', url: '/api/employee/summary' },
];

const results = ref([]);
const busy = ref(false);

async function run() {
    busy.value = true;
    results.value = [];

    for (const target of targets) {
        try {
            const response = await api.get(target.url);

            results.value.push({
                ...target,
                ok: true,
                status: response.status,
                note: JSON.stringify(response.data),
            });
        } catch (error) {
            results.value.push({
                ...target,
                ok: false,
                status: error.response?.status ?? 'ERR',
                note: error.response?.data?.message ?? error.message,
            });
        }
    }

    busy.value = false;
}
</script>

<template>
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Uji pembatasan akses API (sementara)</h2>
            <button type="button" class="btn btn-primary btn-sm" :class="{ 'is-loading': busy }" :disabled="busy" @click="run">
                Jalankan Tes
            </button>
        </div>

        <div class="card-body">
            <p class="text-muted" style="margin-bottom: 0">
                Satu endpoint harus berstatus 200 dan satunya 403, sesuai role akun yang sedang login.
            </p>
        </div>

        <div v-if="results.length" class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Endpoint</th>
                        <th>Status</th>
                        <th>Respons</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in results" :key="row.url">
                        <td class="cell-mono">{{ row.label }}</td>
                        <td>
                            <span class="badge" :class="row.ok ? 'badge-success' : 'badge-danger'">{{ row.status }}</span>
                        </td>
                        <td>{{ row.note }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
