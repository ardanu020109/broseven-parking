<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import {
    Car,
    ClipboardList,
    Inbox,
    RefreshCw,
    TrendingUp,
    TriangleAlert,
    UserCheck,
    UserPlus,
    Users,
    Wallet,
} from 'lucide-vue-next';
import StatCard from '@/components/StatCard.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import RevenueChart from '@/components/charts/RevenueChart.vue';
import TrafficChart from '@/components/charts/TrafficChart.vue';
import { fetchAdminDashboard } from '@/services/dashboard';
import { useAuth } from '@/composables/useAuth';
import { useCurrency } from '@/composables/useCurrency';
import { useDateFormat } from '@/composables/useDateFormat';
import { useToast } from '@/composables/useToast';

const RANGES = [
    { value: 7, label: '7 Hari' },
    { value: 14, label: '14 Hari' },
    { value: 30, label: '30 Hari' },
];
const POLL_MS = 60000;

const { user } = useAuth();
const { formatRupiah } = useCurrency();
const { formatDate, formatDateTime, formatIsoDate } = useDateFormat();
const toast = useToast();

const days = ref(7);
const data = ref(null);
const loading = ref(true);
const refreshing = ref(false);
const error = ref('');

let requestId = 0;
let timer = null;

const numberFormat = new Intl.NumberFormat('id-ID');
const count = (value) => numberFormat.format(value ?? 0);

const stats = computed(() => data.value?.stats ?? null);
const period = computed(() => data.value?.period ?? null);
const series = computed(() => data.value?.series ?? []);

const hasRevenue = computed(() => series.value.some((row) => row.revenue > 0));
const hasTraffic = computed(() => series.value.some((row) => row.entries > 0 || row.exits > 0));

const rangeText = computed(() =>
    data.value ? `${formatIsoDate(data.value.range.start)} - ${formatIsoDate(data.value.range.end)}` : ''
);

const cards = computed(() => {
    const s = stats.value;
    const pending = s?.pending_users ?? 0;

    return [
        { key: 'users', label: 'Total Pengguna', value: count(s?.total_users), note: 'Seluruh akun terdaftar', icon: Users, tone: 'blue' },
        { key: 'employees', label: 'Karyawan Aktif', value: count(s?.active_employees), note: 'Akun karyawan berstatus aktif', icon: UserCheck, tone: 'blue' },
        {
            key: 'pending',
            label: 'Menunggu Persetujuan',
            value: count(pending),
            note: pending > 0 ? 'Klik untuk meninjau pendaftar' : 'Tidak ada antrean',
            icon: UserPlus,
            tone: 'yellow',
            to: '/admin/pengguna',
            highlight: pending > 0,
        },
        { key: 'parked', label: 'Kendaraan Parkir', value: count(s?.parked_now), note: 'Sedang berada di lokasi', icon: Car, tone: 'navy' },
        { key: 'transactions', label: 'Transaksi Hari Ini', value: count(s?.transactions_today), note: 'Karcis diterbitkan hari ini', icon: ClipboardList, tone: 'blue' },
        {
            key: 'revenue-today',
            label: 'Pendapatan Hari Ini',
            value: formatRupiah(s?.revenue_today ?? 0),
            note: data.value ? formatDate(data.value.generated_at) : '',
            icon: Wallet,
            tone: 'navy',
        },
        { key: 'revenue-month', label: 'Pendapatan Bulan Ini', value: formatRupiah(s?.revenue_month ?? 0), note: 'Bulan berjalan', icon: TrendingUp, tone: 'yellow' },
    ];
});

function messageFor(err) {
    return err.response
        ? 'Data dashboard gagal dimuat. Silakan coba lagi.'
        : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.';
}

async function load({ silent = false } = {}) {
    const id = ++requestId;

    if (!silent) {
        error.value = '';

        if (data.value) {
            refreshing.value = true;
        } else {
            loading.value = true;
        }
    }

    try {
        const result = await fetchAdminDashboard(days.value);

        // Abaikan respons usang (misalnya rentang diganti saat permintaan lama masih berjalan).
        if (id !== requestId) return;

        data.value = result;
        error.value = '';
    } catch (err) {
        if (id !== requestId || silent) return;

        if (data.value) {
            toast.error(messageFor(err));
        } else {
            error.value = messageFor(err);
        }
    } finally {
        if (id === requestId) {
            loading.value = false;
            refreshing.value = false;
        }
    }
}

function activityTone(action = '') {
    if (action.startsWith('security.')) return 'danger';
    if (action.startsWith('payment.')) return 'success';
    if (action.startsWith('ticket.')) return 'info';
    if (action.startsWith('user.')) return 'warning';

    return 'neutral';
}

watch(days, () => load());

onMounted(() => {
    load();

    timer = setInterval(() => {
        if (!document.hidden) {
            load({ silent: true });
        }
    }, POLL_MS);
});

onBeforeUnmount(() => clearInterval(timer));
</script>

<template>
    <div class="animate-in">
        <div class="page-header">
            <div>
                <h1 class="page-title">Halo, {{ user?.name }}</h1>
                <p class="page-subtitle">
                    Ringkasan operasional BroSeven! Parking.
                    <span v-if="data">Diperbarui {{ formatDateTime(data.generated_at) }}.</span>
                </p>
            </div>

            <div class="page-actions">
                <div class="segmented" role="group" aria-label="Rentang grafik">
                    <button
                        v-for="range in RANGES"
                        :key="range.value"
                        type="button"
                        :class="{ 'is-active': days === range.value }"
                        :aria-pressed="days === range.value"
                        @click="days = range.value"
                    >
                        {{ range.label }}
                    </button>
                </div>

                <button type="button" class="btn btn-secondary" :disabled="loading || refreshing" @click="load()">
                    <RefreshCw :size="17" :class="{ 'is-spinning': refreshing }" /> Muat Ulang
                </button>
            </div>
        </div>

        <!-- Gagal memuat (belum ada data sama sekali) -->
        <div v-if="error && !data" class="card">
            <div class="empty-state">
                <span class="empty-state-icon"><TriangleAlert :size="28" /></span>
                <h2 class="empty-state-title">Dashboard gagal dimuat</h2>
                <p class="empty-state-text">{{ error }}</p>
                <button type="button" class="btn btn-primary" @click="load()">Coba Lagi</button>
            </div>
        </div>

        <div v-else class="stack dash-content" :class="{ 'is-refreshing': refreshing }">
            <!-- Kartu statistik -->
            <section class="stats-grid stats-grid--dashboard" aria-label="Statistik utama">
                <StatCard
                    v-for="card in cards"
                    :key="card.key"
                    :label="card.label"
                    :value="card.value"
                    :note="card.note"
                    :icon="card.icon"
                    :tone="card.tone"
                    :to="card.to"
                    :highlight="card.highlight"
                    :loading="!data"
                />
            </section>

            <!-- Ringkasan periode -->
            <section class="card">
                <div class="card-header">
                    <h2 class="card-title">Ringkasan {{ days }} Hari Terakhir</h2>
                    <span class="text-muted text-sm">{{ rangeText }}</span>
                </div>

                <div v-if="!period" class="card-body skel-stack">
                    <span class="skeleton"></span>
                    <span class="skeleton skeleton--short"></span>
                </div>

                <div v-else class="period-grid">
                    <div class="period-item">
                        <span class="period-label">Total Pendapatan</span>
                        <strong class="period-value">{{ formatRupiah(period.revenue) }}</strong>
                    </div>
                    <div class="period-item">
                        <span class="period-label">Transaksi Dibayar</span>
                        <strong class="period-value">{{ count(period.paid_transactions) }}</strong>
                    </div>
                    <div class="period-item">
                        <span class="period-label">Rata-rata per Transaksi</span>
                        <strong class="period-value">{{ formatRupiah(period.average_fee) }}</strong>
                    </div>
                    <div class="period-item">
                        <span class="period-label">Kendaraan Masuk</span>
                        <strong class="period-value">{{ count(period.vehicles_in) }}</strong>
                    </div>
                    <div class="period-item">
                        <span class="period-label">Kendaraan Keluar</span>
                        <strong class="period-value">{{ count(period.vehicles_out) }}</strong>
                    </div>
                </div>
            </section>

            <!-- Grafik -->
            <section class="grid-2">
                <div class="card">
                    <div class="card-header">
                        <h2 class="card-title">Pendapatan Harian</h2>
                        <span class="text-muted text-sm">{{ days }} hari terakhir</span>
                    </div>
                    <div class="card-body">
                        <div v-if="!data" class="chart-box"><span class="skeleton chart-skeleton"></span></div>
                        <RevenueChart v-else-if="hasRevenue" :series="series" />
                        <div v-else class="empty-state empty-state--compact chart-box">
                            <span class="empty-state-icon"><Inbox :size="24" /></span>
                            <p class="empty-state-text">Belum ada pendapatan pada periode ini.</p>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <h2 class="card-title">Kendaraan Masuk dan Keluar</h2>
                        <span class="text-muted text-sm">{{ days }} hari terakhir</span>
                    </div>
                    <div class="card-body">
                        <div v-if="!data" class="chart-box"><span class="skeleton chart-skeleton"></span></div>
                        <TrafficChart v-else-if="hasTraffic" :series="series" />
                        <div v-else class="empty-state empty-state--compact chart-box">
                            <span class="empty-state-icon"><Inbox :size="24" /></span>
                            <p class="empty-state-text">Belum ada kendaraan masuk atau keluar pada periode ini.</p>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Transaksi terbaru -->
            <section class="card">
                <div class="card-header">
                    <h2 class="card-title">Transaksi Parkir Terbaru</h2>
                    <RouterLink to="/admin/transaksi" class="btn btn-ghost btn-sm">Lihat semua</RouterLink>
                </div>

                <div v-if="!data" class="card-body skel-stack">
                    <span v-for="n in 4" :key="n" class="skeleton"></span>
                </div>

                <div v-else-if="!data.recent_transactions.length" class="empty-state empty-state--compact">
                    <span class="empty-state-icon"><Inbox :size="24" /></span>
                    <h3 class="empty-state-title">Belum ada transaksi</h3>
                    <p class="empty-state-text">Transaksi akan muncul setelah karyawan mencatat kendaraan masuk.</p>
                </div>

                <div v-else class="table-wrap">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>No. Karcis</th>
                                <th>Nopol</th>
                                <th>Jenis</th>
                                <th>Petugas</th>
                                <th>Waktu Masuk</th>
                                <th>Waktu Keluar</th>
                                <th class="cell-right">Total</th>
                                <th>Pembayaran</th>
                                <th>Karcis</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in data.recent_transactions" :key="row.id">
                                <td class="cell-strong cell-mono">{{ row.ticket_number }}</td>
                                <td class="fw-600">{{ row.plate_number }}</td>
                                <td>{{ row.vehicle_type_label }}</td>
                                <td>{{ row.employee_name ?? '-' }}</td>
                                <td class="cell-nowrap">{{ formatDateTime(row.entry_at) }}</td>
                                <td class="cell-nowrap">{{ formatDateTime(row.exit_at) }}</td>
                                <td class="cell-right fw-600">
                                    {{ row.total_fee !== null ? formatRupiah(row.total_fee) : '-' }}
                                </td>
                                <td><StatusBadge type="payment" :value="row.payment_status" /></td>
                                <td><StatusBadge type="ticket" :value="row.ticket_status" /></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Karyawan aktif dan registrasi terbaru -->
            <section class="grid-2">
                <div class="card">
                    <div class="card-header">
                        <h2 class="card-title">Karyawan Aktif</h2>
                        <span class="text-muted text-sm">Performa hari ini</span>
                    </div>

                    <div v-if="!data" class="card-body skel-stack">
                        <span v-for="n in 3" :key="n" class="skeleton"></span>
                    </div>

                    <div v-else-if="!data.active_employees.length" class="empty-state empty-state--compact">
                        <span class="empty-state-icon"><Inbox :size="24" /></span>
                        <h3 class="empty-state-title">Belum ada karyawan aktif</h3>
                        <p class="empty-state-text">Setujui pendaftaran karyawan agar mereka dapat bekerja.</p>
                    </div>

                    <div v-else class="table-wrap">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Karyawan</th>
                                    <th>Login Terakhir</th>
                                    <th class="cell-right">Parkir</th>
                                    <th class="cell-right">Transaksi</th>
                                    <th class="cell-right">Pendapatan</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in data.active_employees" :key="row.id">
                                    <td>
                                        <div class="cell-strong">{{ row.name }}</div>
                                        <div class="cell-sub">{{ row.email }}</div>
                                    </td>
                                    <td class="cell-nowrap">{{ formatDateTime(row.last_login_at) }}</td>
                                    <td class="cell-right">{{ count(row.parked_now) }}</td>
                                    <td class="cell-right">{{ count(row.today_transactions) }}</td>
                                    <td class="cell-right fw-600">{{ formatRupiah(row.today_revenue) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <h2 class="card-title">Registrasi Terbaru</h2>
                        <RouterLink to="/admin/pengguna" class="btn btn-ghost btn-sm">Kelola</RouterLink>
                    </div>

                    <div v-if="!data" class="card-body skel-stack">
                        <span v-for="n in 3" :key="n" class="skeleton"></span>
                    </div>

                    <div v-else-if="!data.recent_registrations.length" class="empty-state empty-state--compact">
                        <span class="empty-state-icon"><Inbox :size="24" /></span>
                        <h3 class="empty-state-title">Belum ada registrasi</h3>
                        <p class="empty-state-text">Pendaftaran karyawan baru akan muncul di sini.</p>
                    </div>

                    <div v-else class="table-wrap">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Calon Karyawan</th>
                                    <th>Telepon</th>
                                    <th>Tanggal Daftar</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in data.recent_registrations" :key="row.id">
                                    <td>
                                        <div class="cell-strong">{{ row.name }}</div>
                                        <div class="cell-sub">{{ row.email }}</div>
                                    </td>
                                    <td class="cell-nowrap">{{ row.phone ?? '-' }}</td>
                                    <td class="cell-nowrap">{{ formatDateTime(row.created_at) }}</td>
                                    <td><StatusBadge type="user" :value="row.status" /></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- Aktivitas terbaru -->
            <section class="card">
                <div class="card-header">
                    <h2 class="card-title">Aktivitas Operasional Terbaru</h2>
                    <RouterLink to="/admin/aktivitas" class="btn btn-ghost btn-sm">Lihat semua</RouterLink>
                </div>

                <div v-if="!data" class="card-body skel-stack">
                    <span v-for="n in 4" :key="n" class="skeleton"></span>
                </div>

                <div v-else-if="!data.recent_activities.length" class="empty-state empty-state--compact">
                    <span class="empty-state-icon"><Inbox :size="24" /></span>
                    <h3 class="empty-state-title">Belum ada aktivitas</h3>
                    <p class="empty-state-text">Login, transaksi, dan perubahan penting akan tercatat di sini.</p>
                </div>

                <ul v-else class="activity-list">
                    <li v-for="item in data.recent_activities" :key="item.id" class="activity-item">
                        <span class="activity-dot" :class="`activity-dot--${activityTone(item.action)}`"></span>
                        <div class="activity-text">
                            <p>{{ item.description }}</p>
                            <small>
                                {{ item.user_name ?? 'Sistem' }} &middot; {{ formatDateTime(item.created_at) }}
                            </small>
                        </div>
                    </li>
                </ul>
            </section>
        </div>
    </div>
</template>
