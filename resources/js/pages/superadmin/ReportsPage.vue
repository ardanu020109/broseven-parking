<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import {
    Ban,
    Car,
    ClipboardList,
    DoorOpen,
    Download,
    FileSpreadsheet,
    Inbox,
    RefreshCw,
    TrendingUp,
    TriangleAlert,
    Wallet,
} from 'lucide-vue-next';
import DateField from '@/components/DateField.vue';
import StatCard from '@/components/StatCard.vue';
import ReportChart from '@/components/charts/ReportChart.vue';
import { describeExportError, exportReport, fetchReport } from '@/services/reports';
import { useCurrency } from '@/composables/useCurrency';
import { useDateFormat } from '@/composables/useDateFormat';
import { useReportLabels } from '@/composables/useReportLabels';
import { useToast } from '@/composables/useToast';

const MAX_DAYS = 1830;
const DAY_GROUP_MAX_DAYS = 366;
const CUSTOM_DEBOUNCE_MS = 500;

const PRESETS = [
    { key: 'today', label: 'Hari Ini' },
    { key: 'yesterday', label: 'Kemarin' },
    { key: 'week', label: 'Minggu Ini' },
    { key: 'month', label: 'Bulan Ini' },
    { key: 'year', label: 'Tahun Ini' },
    { key: 'custom', label: 'Rentang Kustom' },
];
const GROUPS = [
    { key: 'auto', label: 'Otomatis' },
    { key: 'day', label: 'Per Hari' },
    { key: 'month', label: 'Per Bulan' },
    { key: 'year', label: 'Per Tahun' },
];

const { formatRupiah } = useCurrency();
const { formatDateTime, formatIsoDate, parseInputDate, toIsoDate } = useDateFormat();
const { longLabel, percent, groupName } = useReportLabels();
const toast = useToast();

const preset = ref('month');
const dates = reactive({ from: '', to: '' });
const group = ref('auto');

const data = ref(null);
const loading = ref(true);
const refreshing = ref(false);
const error = ref('');
const exporting = ref('');

let requestId = 0;
let timer = null;

const numberFormat = new Intl.NumberFormat('id-ID');
const count = (value) => numberFormat.format(value ?? 0);

function daysBetween(fromIso, toIso) {
    const [fy, fm, fd] = fromIso.split('-').map(Number);
    const [ty, tm, td] = toIso.split('-').map(Number);

    return Math.round((Date.UTC(ty, tm - 1, td) - Date.UTC(fy, fm - 1, fd)) / 86400000) + 1;
}

/* ---------- Validasi rentang kustom ---------- */

const fromIso = computed(() => parseInputDate(dates.from));
const toIso = computed(() => parseInputDate(dates.to));
const todayIso = computed(() => toIsoDate(new Date()));
const rangeDays = computed(() => (fromIso.value && toIso.value ? daysBetween(fromIso.value, toIso.value) : null));

const customProblem = computed(() => {
    if (preset.value !== 'custom') return '';

    if ((dates.from.length === 10 && !fromIso.value) || (dates.to.length === 10 && !toIso.value)) {
        return 'Tanggal tidak ada. Gunakan format dd/mm/yyyy yang valid.';
    }

    if (!fromIso.value || !toIso.value) return '';
    if (toIso.value < fromIso.value) return 'Tanggal akhir tidak boleh sebelum tanggal awal.';
    if (toIso.value > todayIso.value) return 'Tanggal akhir tidak boleh setelah hari ini.';
    if (rangeDays.value > MAX_DAYS) return `Rentang maksimal ${count(MAX_DAYS)} hari (sekitar 5 tahun).`;

    return '';
});

const customReady = computed(
    () => preset.value !== 'custom' || (fromIso.value !== null && toIso.value !== null && customProblem.value === '')
);

const dayAllowed = computed(() => preset.value !== 'custom' || rangeDays.value === null || rangeDays.value <= DAY_GROUP_MAX_DAYS);

watch(dayAllowed, (allowed) => {
    if (!allowed && group.value === 'day') group.value = 'auto';
});

/* ---------- Pemuatan data ---------- */

const params = computed(() => {
    const query = { preset: preset.value };

    if (preset.value === 'custom') {
        query.date_from = fromIso.value;
        query.date_to = toIso.value;
    }

    if (group.value !== 'auto') query.group = group.value;

    return query;
});

const signature = computed(() => JSON.stringify(params.value));

function messageFor(err) {
    return err.response
        ? 'Laporan gagal dimuat. Silakan coba lagi.'
        : 'Tidak dapat terhubung ke server. Periksa koneksi Anda.';
}

async function load() {
    if (!customReady.value) return;

    const id = ++requestId;

    error.value = '';

    if (data.value) {
        refreshing.value = true;
    } else {
        loading.value = true;
    }

    try {
        const result = await fetchReport(params.value);

        // Abaikan respons usang (filter sudah berganti saat permintaan berjalan).
        if (id !== requestId) return;

        data.value = result;
    } catch (err) {
        if (id !== requestId) return;

        if (data.value) {
            toast.error(
                err.response?.status === 422
                    ? (Object.values(err.response.data.errors ?? {}).flat()[0] ?? messageFor(err))
                    : messageFor(err)
            );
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

watch(signature, () => {
    clearTimeout(timer);
    timer = setTimeout(load, preset.value === 'custom' ? CUSTOM_DEBOUNCE_MS : 0);
});

function selectPreset(key) {
    preset.value = key;

    // Rentang kustom langsung diisi dengan periode yang sedang ditampilkan.
    if (key === 'custom' && !dates.from && !dates.to && data.value) {
        dates.from = formatIsoDate(data.value.period.from);
        dates.to = formatIsoDate(data.value.period.to);
    }
}

/* ---------- Ekspor ---------- */

function saveBlob(blob, filename) {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');

    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();

    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

async function doExport(type) {
    if (exporting.value || !data.value || !customReady.value) return;

    exporting.value = type;

    try {
        const { blob, filename } = await exportReport(type, params.value);

        saveBlob(blob, filename);
        toast.success(`Berkas ${filename} berhasil diunduh.`);
    } catch (err) {
        toast.error(await describeExportError(err));
    } finally {
        exporting.value = '';
    }
}

/* ---------- Turunan tampilan ---------- */

const summary = computed(() => data.value?.summary ?? null);
const period = computed(() => data.value?.period ?? null);
const series = computed(() => data.value?.series ?? []);
const resolvedGroup = computed(() => period.value?.group ?? 'day');

const hasRevenue = computed(() => series.value.some((row) => row.revenue > 0));
const hasTraffic = computed(() => series.value.some((row) => row.entries > 0 || row.exits > 0));

const cards = computed(() => {
    const s = summary.value;

    return [
        { key: 'in', label: 'Kendaraan Masuk', value: count(s?.vehicles_in), note: 'Karcis diterbitkan (tanpa yang dibatalkan)', icon: Car, tone: 'blue' },
        { key: 'out', label: 'Kendaraan Keluar', value: count(s?.vehicles_out), note: 'Karcis selesai pada periode ini', icon: DoorOpen, tone: 'blue' },
        {
            key: 'trx',
            label: 'Total Transaksi',
            value: count(s?.transactions),
            note: s?.free_transactions ? `${count(s.free_transactions)} gratis (masa toleransi)` : 'Pembayaran yang dicatat',
            icon: ClipboardList,
            tone: 'blue',
        },
        { key: 'revenue', label: 'Total Pendapatan', value: formatRupiah(s?.revenue ?? 0), note: 'Berdasarkan tanggal pembayaran', icon: Wallet, tone: 'navy' },
        { key: 'avg', label: 'Rata-rata per Transaksi', value: formatRupiah(s?.average_fee ?? 0), note: 'Termasuk transaksi gratis', icon: TrendingUp, tone: 'yellow' },
        { key: 'cancel', label: 'Karcis Dibatalkan', value: count(s?.cancelled), note: 'Berdasarkan tanggal masuk', icon: Ban, tone: 'yellow' },
    ];
});

const periodLine = computed(() =>
    period.value
        ? `${formatIsoDate(period.value.from)} - ${formatIsoDate(period.value.to)} (${count(period.value.days)} hari)`
        : ''
);

onMounted(load);
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <div class="animate-in">
        <div class="page-header">
            <div>
                <h1 class="page-title">Laporan</h1>
                <p class="page-subtitle">Ringkasan kendaraan, transaksi, dan pendapatan parkir dari seluruh karyawan.</p>
            </div>

            <div class="page-actions">
                <button type="button" class="btn btn-secondary" :disabled="loading || refreshing || !customReady" @click="load()">
                    <RefreshCw :size="17" :class="{ 'is-spinning': refreshing }" /> Muat Ulang
                </button>
                <button
                    type="button"
                    class="btn btn-secondary"
                    :class="{ 'is-loading': exporting === 'summary' }"
                    :disabled="!data || !customReady || exporting !== ''"
                    @click="doExport('summary')"
                >
                    <FileSpreadsheet :size="17" /> Ekspor Ringkasan
                </button>
                <button
                    type="button"
                    class="btn btn-primary"
                    :class="{ 'is-loading': exporting === 'transactions' }"
                    :disabled="!data || !customReady || exporting !== ''"
                    @click="doExport('transactions')"
                >
                    <Download :size="17" /> Ekspor Rincian Transaksi
                </button>
            </div>
        </div>

        <div v-if="error && !data" class="card">
            <div class="empty-state">
                <span class="empty-state-icon"><TriangleAlert :size="28" /></span>
                <h2 class="empty-state-title">Laporan gagal dimuat</h2>
                <p class="empty-state-text">{{ error }}</p>
                <button type="button" class="btn btn-primary" @click="load()">Coba Lagi</button>
            </div>
        </div>

        <div v-else class="stack">
            <!-- Filter -->
            <section class="card report-filter" aria-label="Filter laporan">
                <div class="preset-row" role="group" aria-label="Periode">
                    <button
                        v-for="item in PRESETS"
                        :key="item.key"
                        type="button"
                        class="chip-btn"
                        :class="{ 'is-active': preset === item.key }"
                        :aria-pressed="preset === item.key"
                        @click="selectPreset(item.key)"
                    >
                        {{ item.label }}
                    </button>
                </div>

                <div v-if="preset === 'custom'" class="report-custom">
                    <div class="field">
                        <label class="label" for="r_from">Tanggal awal</label>
                        <DateField id="r_from" v-model="dates.from" :invalid="!!customProblem" />
                    </div>

                    <div class="field">
                        <label class="label" for="r_to">Tanggal akhir</label>
                        <DateField id="r_to" v-model="dates.to" :invalid="!!customProblem" />
                    </div>
                </div>

                <p v-if="customProblem" class="field-error" style="margin: 0">{{ customProblem }}</p>
                <p v-else-if="preset === 'custom' && !customReady" class="field-hint" style="margin: 0">
                    Isi tanggal awal dan akhir (dd/mm/yyyy) untuk menampilkan laporan.
                </p>

                <div class="report-meta">
                    <span class="period-line">
                        <template v-if="period">
                            {{ periodLine }}
                            <span class="text-muted fw-600"> &middot; dikelompokkan per {{ groupName[resolvedGroup] }}</span>
                        </template>
                        <span v-else class="skeleton" style="display: inline-block; width: 220px"></span>
                    </span>

                    <div class="segmented" role="group" aria-label="Pengelompokan">
                        <button
                            v-for="item in GROUPS"
                            :key="item.key"
                            type="button"
                            :class="{ 'is-active': group === item.key }"
                            :aria-pressed="group === item.key"
                            :disabled="item.key === 'day' && !dayAllowed"
                            :title="item.key === 'day' && !dayAllowed ? 'Per hari hanya untuk rentang maksimal 366 hari' : undefined"
                            @click="group = item.key"
                        >
                            {{ item.label }}
                        </button>
                    </div>
                </div>
            </section>

            <div class="stack dash-content" :class="{ 'is-refreshing': refreshing }">
                <!-- Ringkasan -->
                <section class="stats-grid stats-grid--report" aria-label="Ringkasan">
                    <StatCard
                        v-for="card in cards"
                        :key="card.key"
                        :label="card.label"
                        :value="card.value"
                        :note="card.note"
                        :icon="card.icon"
                        :tone="card.tone"
                        :loading="!data"
                    />
                </section>

                <!-- Grafik -->
                <section class="grid-2">
                    <div class="card">
                        <div class="card-header">
                            <h2 class="card-title">Pendapatan</h2>
                            <span class="text-muted text-sm">per {{ groupName[resolvedGroup] }}</span>
                        </div>
                        <div class="card-body">
                            <div v-if="!data" class="chart-box"><span class="skeleton chart-skeleton"></span></div>
                            <ReportChart v-else-if="hasRevenue" :rows="series" :group="resolvedGroup" kind="revenue" />
                            <div v-else class="empty-state empty-state--compact chart-box">
                                <span class="empty-state-icon"><Inbox :size="24" /></span>
                                <p class="empty-state-text">Belum ada pendapatan pada periode ini.</p>
                            </div>
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-header">
                            <h2 class="card-title">Kendaraan Masuk dan Keluar</h2>
                            <span class="text-muted text-sm">per {{ groupName[resolvedGroup] }}</span>
                        </div>
                        <div class="card-body">
                            <div v-if="!data" class="chart-box"><span class="skeleton chart-skeleton"></span></div>
                            <ReportChart v-else-if="hasTraffic" :rows="series" :group="resolvedGroup" kind="traffic" />
                            <div v-else class="empty-state empty-state--compact chart-box">
                                <span class="empty-state-icon"><Inbox :size="24" /></span>
                                <p class="empty-state-text">Belum ada kendaraan masuk atau keluar pada periode ini.</p>
                            </div>
                        </div>
                    </div>
                </section>

                <!-- Tabel per periode -->
                <section class="card">
                    <div class="card-header">
                        <h2 class="card-title">Pendapatan per {{ groupName[resolvedGroup] }}</h2>
                        <span v-if="data" class="text-muted text-sm">{{ count(series.length) }} periode</span>
                    </div>

                    <div v-if="!data" class="card-body skel-stack">
                        <span v-for="n in 5" :key="n" class="skeleton"></span>
                    </div>

                    <div v-else class="table-wrap scroll-y">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Periode</th>
                                    <th class="cell-right">Kendaraan Masuk</th>
                                    <th class="cell-right">Kendaraan Keluar</th>
                                    <th class="cell-right">Transaksi</th>
                                    <th class="cell-right">Pendapatan</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in series" :key="row.key">
                                    <td class="cell-nowrap fw-600">{{ longLabel(row.key, resolvedGroup) }}</td>
                                    <td class="cell-right">{{ count(row.entries) }}</td>
                                    <td class="cell-right">{{ count(row.exits) }}</td>
                                    <td class="cell-right">{{ count(row.transactions) }}</td>
                                    <td class="cell-right fw-600">{{ formatRupiah(row.revenue) }}</td>
                                </tr>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td>Total</td>
                                    <td class="cell-right">{{ count(summary.vehicles_in) }}</td>
                                    <td class="cell-right">{{ count(summary.vehicles_out) }}</td>
                                    <td class="cell-right">{{ count(summary.transactions) }}</td>
                                    <td class="cell-right">{{ formatRupiah(summary.revenue) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </section>

                <!-- Per karyawan -->
                <section class="card">
                    <div class="card-header">
                        <h2 class="card-title">Pendapatan per Karyawan</h2>
                    </div>

                    <div v-if="!data" class="card-body skel-stack">
                        <span v-for="n in 3" :key="n" class="skeleton"></span>
                    </div>

                    <div v-else-if="!data.by_employee.length" class="empty-state empty-state--compact">
                        <span class="empty-state-icon"><Inbox :size="24" /></span>
                        <p class="empty-state-text">Belum ada pembayaran pada periode ini.</p>
                    </div>

                    <div v-else class="table-wrap">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Karyawan</th>
                                    <th class="cell-right">Transaksi</th>
                                    <th class="cell-right">Pendapatan</th>
                                    <th>Persentase</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in data.by_employee" :key="row.id">
                                    <td class="cell-strong">{{ row.name }}</td>
                                    <td class="cell-right">{{ count(row.transactions) }}</td>
                                    <td class="cell-right fw-600">{{ formatRupiah(row.revenue) }}</td>
                                    <td class="share-cell">
                                        <div class="share">
                                            <span class="share-track"><span class="share-bar" :style="{ width: `${row.share_pm / 10}%` }"></span></span>
                                            <span class="share-text">{{ percent(row.share_pm) }}</span>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <!-- Per jenis kendaraan dan metode -->
                <section class="grid-2">
                    <div class="card">
                        <div class="card-header">
                            <h2 class="card-title">Pendapatan per Jenis Kendaraan</h2>
                        </div>

                        <div v-if="!data" class="card-body skel-stack">
                            <span v-for="n in 3" :key="n" class="skeleton"></span>
                        </div>

                        <div v-else-if="!data.by_vehicle_type.length" class="empty-state empty-state--compact">
                            <span class="empty-state-icon"><Inbox :size="24" /></span>
                            <p class="empty-state-text">Belum ada pembayaran pada periode ini.</p>
                        </div>

                        <div v-else class="table-wrap">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>Jenis</th>
                                        <th class="cell-right">Transaksi</th>
                                        <th class="cell-right">Pendapatan</th>
                                        <th>Persentase</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="row in data.by_vehicle_type" :key="row.type">
                                        <td class="cell-strong">{{ row.label }}</td>
                                        <td class="cell-right">{{ count(row.transactions) }}</td>
                                        <td class="cell-right fw-600">{{ formatRupiah(row.revenue) }}</td>
                                        <td class="share-cell">
                                            <div class="share">
                                                <span class="share-track"><span class="share-bar" :style="{ width: `${row.share_pm / 10}%` }"></span></span>
                                                <span class="share-text">{{ percent(row.share_pm) }}</span>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-header">
                            <h2 class="card-title">Pendapatan per Metode Pembayaran</h2>
                        </div>

                        <div v-if="!data" class="card-body skel-stack">
                            <span v-for="n in 3" :key="n" class="skeleton"></span>
                        </div>

                        <div v-else-if="!data.by_method.length" class="empty-state empty-state--compact">
                            <span class="empty-state-icon"><Inbox :size="24" /></span>
                            <p class="empty-state-text">Belum ada pembayaran pada periode ini.</p>
                        </div>

                        <div v-else class="table-wrap">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>Metode</th>
                                        <th class="cell-right">Transaksi</th>
                                        <th class="cell-right">Pendapatan</th>
                                        <th>Persentase</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="row in data.by_method" :key="row.method">
                                        <td class="cell-strong">{{ row.label }}</td>
                                        <td class="cell-right">{{ count(row.transactions) }}</td>
                                        <td class="cell-right fw-600">{{ formatRupiah(row.revenue) }}</td>
                                        <td class="share-cell">
                                            <div class="share">
                                                <span class="share-track"><span class="share-bar" :style="{ width: `${row.share_pm / 10}%` }"></span></span>
                                                <span class="share-text">{{ percent(row.share_pm) }}</span>
                                            </div>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>

                <p v-if="data" class="text-muted text-sm report-note">
                    Dibuat {{ formatDateTime(data.generated_at) }}. Pendapatan dan transaksi dihitung berdasarkan tanggal pembayaran,
                    kendaraan masuk berdasarkan tanggal masuk, dan kendaraan keluar berdasarkan tanggal keluar. Persentase dibulatkan
                    ke 0,1% sehingga jumlahnya bisa berselisih 0,1%.
                </p>
            </div>
        </div>
    </div>
</template>
