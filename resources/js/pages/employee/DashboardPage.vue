<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import {
    Car,
    ClipboardList,
    Clock,
    DoorOpen,
    History,
    Inbox,
    LogIn,
    LogOut,
    RefreshCw,
    ScanLine,
    Ticket,
    TriangleAlert,
    Wallet,
} from 'lucide-vue-next';
import StatCard from '@/components/StatCard.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { fetchEmployeeDashboard } from '@/services/employeeDashboard';
import { useAuth } from '@/composables/useAuth';
import { useCurrency } from '@/composables/useCurrency';
import { useDateFormat } from '@/composables/useDateFormat';
import { useDuration } from '@/composables/useDuration';
import { useToast } from '@/composables/useToast';

const POLL_MS = 60000;
const LONG_PARKING_MINUTES = 720;

const QUICK_ACTIONS = [
    {
        key: 'entry',
        title: 'Kendaraan Masuk',
        desc: 'Catat kendaraan dan terbitkan karcis',
        to: '/karyawan/kendaraan-masuk',
        icon: Car,
        primary: true,
    },
    {
        key: 'tickets',
        title: 'Aktifkan Karcis',
        desc: 'Kelola karcis dan format nomor',
        to: '/karyawan/karcis',
        icon: Ticket,
    },
    {
        key: 'scan',
        title: 'Validasi QR Code',
        desc: 'Pindai karcis untuk cek biaya',
        to: '/karyawan/validasi-qr',
        icon: ScanLine,
    },
    {
        key: 'exit',
        title: 'Kendaraan Keluar',
        desc: 'Proses pembayaran dan keluar',
        to: '/karyawan/kendaraan-keluar',
        icon: DoorOpen,
    },
    {
        key: 'history',
        title: 'Riwayat Parkir',
        desc: 'Lihat transaksi milik Anda',
        to: '/karyawan/riwayat',
        icon: History,
    },
];

const { user } = useAuth();
const { formatRupiah } = useCurrency();
const { formatDate, formatDateTime } = useDateFormat();
const { formatDuration } = useDuration();
const toast = useToast();

const data = ref(null);
const loading = ref(true);
const refreshing = ref(false);
const error = ref('');

let requestId = 0;
let timer = null;

const numberFormat = new Intl.NumberFormat('id-ID');
const count = (value) => numberFormat.format(value ?? 0);

const stats = computed(() => data.value?.stats ?? null);

/** Sapaan sesuai jam di Makassar (WITA). */
const greeting = computed(() => {
    const hour = Number(
        new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Makassar', hour: '2-digit', hourCycle: 'h23' }).format(
            new Date()
        )
    );

    if (hour >= 4 && hour < 11) return 'Selamat pagi';
    if (hour >= 11 && hour < 15) return 'Selamat siang';
    if (hour >= 15 && hour < 18) return 'Selamat sore';

    return 'Selamat malam';
});

const cards = computed(() => {
    const s = stats.value;
    const oldest = s?.oldest_parked_minutes;

    return [
        {
            key: 'parked',
            label: 'Kendaraan Parkir',
            value: count(s?.parked_now),
            note: oldest !== null && oldest !== undefined ? `Terlama ${formatDuration(oldest)}` : 'Belum ada kendaraan parkir',
            icon: Car,
            tone: 'navy',
            to: '/karyawan/karcis',
        },
        { key: 'entries', label: 'Masuk Hari Ini', value: count(s?.entries_today), note: 'Karcis diterbitkan hari ini', icon: LogIn, tone: 'blue' },
        { key: 'exits', label: 'Keluar Hari Ini', value: count(s?.exits_today), note: 'Kendaraan sudah keluar', icon: LogOut, tone: 'blue' },
        { key: 'transactions', label: 'Transaksi Hari Ini', value: count(s?.transactions_today), note: 'Pembayaran selesai', icon: ClipboardList, tone: 'blue' },
        {
            key: 'revenue',
            label: 'Pendapatan Hari Ini',
            value: formatRupiah(s?.revenue_today ?? 0),
            note: data.value ? formatDate(data.value.generated_at) : '',
            icon: Wallet,
            tone: 'navy',
        },
        {
            key: 'active',
            label: 'Karcis Aktif',
            value: count(s?.active_tickets),
            note: (s?.active_tickets ?? 0) > 0 ? 'Klik untuk melihat karcis' : 'Tidak ada karcis aktif',
            icon: Ticket,
            tone: 'yellow',
            to: '/karyawan/karcis',
        },
        {
            key: 'unpaid',
            label: 'Belum Dibayar',
            value: count(s?.unpaid_transactions),
            note: 'Menunggu pembayaran saat keluar',
            icon: Clock,
            tone: 'yellow',
            to: '/karyawan/kendaraan-keluar',
        },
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
        const result = await fetchEmployeeDashboard();

        // Abaikan respons usang jika ada permintaan yang lebih baru.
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
                <h1 class="page-title">{{ greeting }}, {{ user?.name }}</h1>
                <p class="page-subtitle">
                    Ringkasan operasional parkir Anda hari ini.
                    <span v-if="data">Diperbarui {{ formatDateTime(data.generated_at) }}.</span>
                </p>
            </div>

            <div class="page-actions">
                <button type="button" class="btn btn-secondary" :disabled="loading || refreshing" @click="load()">
                    <RefreshCw :size="17" :class="{ 'is-spinning': refreshing }" /> Muat Ulang
                </button>
            </div>
        </div>

        <div class="stack">
            <!-- Aksi cepat selalu tampil, tidak bergantung pada data -->
            <section aria-label="Aksi cepat">
                <p class="section-label">Aksi Cepat</p>
                <div class="quick-grid">
                    <RouterLink
                        v-for="action in QUICK_ACTIONS"
                        :key="action.key"
                        :to="action.to"
                        class="quick-action"
                        :class="{ 'quick-action--primary': action.primary }"
                    >
                        <span class="quick-icon"><component :is="action.icon" :size="22" /></span>
                        <span>
                            <p class="quick-title">{{ action.title }}</p>
                            <p class="quick-desc">{{ action.desc }}</p>
                        </span>
                    </RouterLink>
                </div>
            </section>

            <!-- Gagal memuat (belum ada data sama sekali) -->
            <div v-if="error && !data" class="card">
                <div class="empty-state">
                    <span class="empty-state-icon"><TriangleAlert :size="28" /></span>
                    <h2 class="empty-state-title">Dashboard gagal dimuat</h2>
                    <p class="empty-state-text">{{ error }}</p>
                    <button type="button" class="btn btn-primary" @click="load()">Coba Lagi</button>
                </div>
            </div>

            <template v-else>
                <div class="stack dash-content" :class="{ 'is-refreshing': refreshing }">
                    <!-- Kartu statistik -->
                    <section aria-label="Statistik hari ini">
                        <p class="section-label">Statistik</p>
                        <div class="stats-grid stats-grid--dashboard">
                            <StatCard
                                v-for="card in cards"
                                :key="card.key"
                                :label="card.label"
                                :value="card.value"
                                :note="card.note"
                                :icon="card.icon"
                                :tone="card.tone"
                                :to="card.to"
                                :loading="!data"
                            />
                        </div>
                    </section>

                    <!-- Kendaraan sedang parkir -->
                    <section class="card">
                        <div class="card-header">
                            <h2 class="card-title">Kendaraan Sedang Parkir</h2>
                            <RouterLink to="/karyawan/karcis" class="btn btn-ghost btn-sm">Lihat semua</RouterLink>
                        </div>

                        <div v-if="!data" class="card-body skel-stack">
                            <span v-for="n in 3" :key="n" class="skeleton"></span>
                        </div>

                        <div v-else-if="!data.parked_vehicles.length" class="empty-state empty-state--compact">
                            <span class="empty-state-icon"><Inbox :size="24" /></span>
                            <h3 class="empty-state-title">Tidak ada kendaraan yang sedang parkir</h3>
                            <p class="empty-state-text">Kendaraan yang Anda catat masuk akan tampil di sini sampai keluar.</p>
                            <RouterLink to="/karyawan/kendaraan-masuk" class="btn btn-primary">
                                <Car :size="18" /> Kendaraan Masuk
                            </RouterLink>
                        </div>

                        <template v-else>
                            <div class="table-wrap">
                                <table class="table">
                                    <thead>
                                        <tr>
                                            <th>No. Karcis</th>
                                            <th>Nopol</th>
                                            <th>Jenis</th>
                                            <th>Waktu Masuk</th>
                                            <th>Durasi</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="row in data.parked_vehicles" :key="row.id">
                                            <td class="cell-strong cell-mono">{{ row.ticket_number }}</td>
                                            <td class="fw-600">{{ row.plate_number }}</td>
                                            <td>{{ row.vehicle_type_label }}</td>
                                            <td class="cell-nowrap">{{ formatDateTime(row.entry_at) }}</td>
                                            <td
                                                class="cell-nowrap"
                                                :class="{ 'duration-long': row.duration_minutes >= LONG_PARKING_MINUTES }"
                                            >
                                                {{ formatDuration(row.duration_minutes) }}
                                            </td>
                                            <td><StatusBadge type="ticket" :value="row.ticket_status" /></td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <div v-if="stats.active_tickets > data.parked_vehicles.length" class="table-note">
                                <span>
                                    Menampilkan {{ data.parked_vehicles.length }} dari {{ count(stats.active_tickets) }} karcis aktif
                                    (yang paling lama parkir).
                                </span>
                                <RouterLink to="/karyawan/karcis">Lihat semua</RouterLink>
                            </div>
                        </template>
                    </section>

                    <!-- Transaksi terbaru -->
                    <section class="card">
                        <div class="card-header">
                            <h2 class="card-title">Transaksi Terbaru Saya</h2>
                            <RouterLink to="/karyawan/riwayat" class="btn btn-ghost btn-sm">Riwayat lengkap</RouterLink>
                        </div>

                        <div v-if="!data" class="card-body skel-stack">
                            <span v-for="n in 4" :key="n" class="skeleton"></span>
                        </div>

                        <div v-else-if="!data.recent_transactions.length" class="empty-state empty-state--compact">
                            <span class="empty-state-icon"><Inbox :size="24" /></span>
                            <h3 class="empty-state-title">Belum ada transaksi</h3>
                            <p class="empty-state-text">Transaksi yang Anda proses akan muncul di sini.</p>
                        </div>

                        <div v-else class="table-wrap">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>No. Karcis</th>
                                        <th>Nopol</th>
                                        <th>Jenis</th>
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
                </div>
            </template>
        </div>
    </div>
</template>
